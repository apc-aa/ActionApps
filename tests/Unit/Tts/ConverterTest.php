<?php

declare(strict_types=1);

namespace Tests\Unit\Tts;

use PHPUnit\Framework\TestCase;
use Tests\Unit\Tts\Fixtures\ConverterHarness;
use Tests\Unit\Tts\Fixtures\ScriptedProvider;

require_once __DIR__ . '/fixtures/MemoryItems.php';
require_once __DIR__ . '/fixtures/ScriptedProvider.php';
require_once __DIR__ . '/fixtures/ConverterHarness.php';

/** One queue task over one item: what it decides from the item, what it pays for, what it writes and deletes. */
final class ConverterTest extends TestCase
{
    use ConverterHarness;

    private const TEXT = 'Žluťoučký kůň úpěl ďábelské ódy.';

    protected function setUp(): void
    {
        $this->startHarness();
    }

    protected function tearDown(): void
    {
        $this->stopHarness();
    }

    public function test_run_itemOrFieldGone_doesNothing(): void
    {
        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([], $this->writes());
        $this->assertSame([], $this->provider->calls);
        $this->assertSame([], $this->log);
    }

    public function test_run_notConvertible_emptiesFieldAndDeletesOwnFile(): void
    {
        $own = $this->nameOf('older text');
        $this->files->store($own, 'mp3');
        $this->put(self::TEXT, $this->files->url($own), convertible: false);

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([[self::ITEM, self::FIELD, '']], $this->writes());
        $this->assertSame([], $this->filesOnDisk());
        $this->assertSame([], $this->provider->calls);
    }

    public function test_run_notConvertible_deletesEveryOwnFileAndPart_evenWithTheFieldEmpty(): void
    {
        // an import or an editor emptied the field earlier; older audio and parts of a cut run are still public
        $own     = [$this->nameOf('older text'), $this->nameOf(self::TEXT), $this->nameOf(self::TEXT, self::FALLBACK)];
        $part    = $this->nameOf('a part');
        $foreign = $this->nameOf(self::TEXT, self::VOICE, self::OTHER);
        foreach ([...$own, $foreign] as $name) {
            $this->files->store($name, 'mp3');
        }
        $this->files->storePart($part, 'part');
        $this->put(self::TEXT, '', convertible: false);

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([], $this->writes(), 'an empty field is not written');
        $this->assertSame([$foreign], $this->filesOnDisk());
    }

    public function test_run_conditionFails_emptiesField_noProviderCall(): void
    {
        $own = $this->nameOf(self::TEXT);
        $this->files->store($own, 'mp3');
        $this->put(self::TEXT, $this->files->url($own), passes: false);

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([[self::ITEM, self::FIELD, '']], $this->writes());
        $this->assertSame([], $this->provider->calls);
        // the item is public: when the condition holds again, the audio is there without paying
        $this->assertSame([$own], $this->filesOnDisk());
    }

    public function test_run_emptyText_emptiesField(): void
    {
        $this->put('', $this->urlOf('older text'));

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([[self::ITEM, self::FIELD, '']], $this->writes());
        $this->assertSame([], $this->provider->calls);

        // an empty field is not written again - a write invalidates the cache of the slice
        $this->items->writes = [];
        $this->converter()->run(self::ITEM, self::FIELD);
        $this->assertSame([], $this->writes());
    }

    public function test_run_addressIsCurrent_doesNothing(): void
    {
        $this->files->store($this->nameOf(self::TEXT), 'mp3');
        $this->put(self::TEXT, $this->urlOf(self::TEXT));

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([], $this->writes());
        $this->assertSame([], $this->provider->calls);
        $this->assertSame([], $this->log);
    }

    public function test_run_addressIsCurrentButTheFileIsGone_convertsAgain_keepsTheNewFile(): void
    {
        // a copy of the item from another AA, or a file deleted by hand
        $this->put(self::TEXT, $this->urlOf(self::TEXT));

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([[self::TEXT, self::VOICE]], $this->provider->calls);
        $this->assertSame([$this->nameOf(self::TEXT)], $this->filesOnDisk());
        $this->assertSame([], $this->writes(), 'the field holds the address already');
    }

    public function test_run_fileOnDiskFieldEmpty_writesAddressWithoutProvider(): void
    {
        $this->files->store($this->nameOf(self::TEXT), 'mp3');
        $this->put(self::TEXT);
        $this->keyState = 'none';   // nothing is paid, so no key is needed

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([[self::ITEM, self::FIELD, $this->urlOf(self::TEXT)]], $this->writes());
        $this->assertSame([], $this->provider->calls);
        $this->assertSame([], $this->log);
    }

    public function test_run_shortText_oneCall_storesFile_writesAddress_recordsChars(): void
    {
        $this->put(self::TEXT);

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([[self::TEXT, self::VOICE]], $this->provider->calls);
        $this->assertSame([$this->nameOf(self::TEXT)], $this->filesOnDisk());
        $this->assertSame(ScriptedProvider::mp3(self::TEXT, self::VOICE), file_get_contents($this->dir . '/' . $this->nameOf(self::TEXT)));
        $this->assertSame([[self::ITEM, self::FIELD, $this->urlOf(self::TEXT)]], $this->writes());
        // characters, not bytes - the service counts characters
        $this->assertSame([self::KEY_ID . ' 32:' . self::VOICE . ':' . self::ITEM . ':' . self::FIELD . ':0'], $this->logOf('TTS'));
        $this->assertSame([], $this->logOf('TTS_ERR'));
    }

    public function test_run_newAddress_deletesThePreviousOwnFile(): void
    {
        $previous = $this->nameOf('older text');
        $this->files->store($previous, 'mp3');
        $this->put(self::TEXT, $this->files->url($previous));

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([[self::ITEM, self::FIELD, $this->urlOf(self::TEXT)]], $this->writes());
        $this->assertSame([$this->nameOf(self::TEXT)], $this->filesOnDisk());
    }

    public function test_run_foreignAddressInField_isReplacedNotDeleted(): void
    {
        // a copy of another item (duplicate, feeding) carries that item's address
        $foreign = $this->nameOf(self::TEXT, self::VOICE, self::OTHER);
        $this->files->store($foreign, 'mp3');
        $this->put(self::TEXT, $this->files->url($foreign));

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([[self::ITEM, self::FIELD, $this->urlOf(self::TEXT)]], $this->writes());
        $expected = [$foreign, $this->nameOf(self::TEXT)];
        sort($expected);
        $this->assertSame($expected, $this->filesOnDisk());
        $this->assertCount(1, $this->provider->calls);
    }

    public function test_run_noKey_recordsFailure_keepsField(): void
    {
        $previous = $this->urlOf('older text');
        $this->put(self::TEXT, $previous);
        $this->keyState = 'none';

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([], $this->writes());
        $this->assertSame($previous, $this->items->address(self::ITEM, self::FIELD));
        $this->assertSame([self::NO_KEY . ' key:' . self::ITEM . ':' . self::FIELD], $this->logOf('TTS_ERR'));
        $this->assertSame([], $this->provider->calls);
        $this->assertSame([], $this->requeued);   // the next store of the item queues it again
    }

    public function test_run_damagedKey_recordsFailure_noRetry(): void
    {
        $this->put(self::TEXT);
        $this->keyState = 'damaged';

        $message = $this->converter()->run(self::ITEM, self::FIELD);   // no exception - the queue would retry it

        $this->assertSame([self::NO_KEY . ' key:' . self::ITEM . ':' . self::FIELD], $this->logOf('TTS_ERR'));
        $this->assertSame([], $this->provider->calls);
        $this->assertSame([], $this->writes());
        $this->assertSame([], $this->requeued);
        $this->assertStringNotContainsString('test-key', $message);
    }

    public function test_run_noProvider_recordsFailure(): void
    {
        $this->put(self::TEXT);
        $this->noProvider = true;

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([self::KEY_ID . ' provider:' . self::ITEM . ':' . self::FIELD], $this->logOf('TTS_ERR'));
        $this->assertSame([], $this->writes());
    }

    public function test_run_fileCanNotBeStored_recordsFailure(): void
    {
        $this->put(self::TEXT);
        $this->provider->answers = [''];   // AudioFiles refuses to store an empty file

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([self::KEY_ID . ' file:' . self::ITEM . ':' . self::FIELD], $this->logOf('TTS_ERR'));
        $this->assertSame([], $this->writes());

        // no upload directory: nothing is paid
        $this->log      = [];
        $this->noFiles  = true;
        $this->provider = new ScriptedProvider();
        $this->converter()->run(self::ITEM, self::FIELD);
        $this->assertSame([self::NO_KEY . ' file:' . self::ITEM . ':' . self::FIELD], $this->logOf('TTS_ERR'));
        $this->assertSame([], $this->provider->calls);
    }

    public function test_run_writeFails_recordsFailure(): void
    {
        $this->put(self::TEXT);
        $this->items->failWrites = true;

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([self::KEY_ID . ' store:' . self::ITEM . ':' . self::FIELD], $this->logOf('TTS_ERR'));
        // the audio is kept: the next run only writes its address
        $this->assertSame([$this->nameOf(self::TEXT)], $this->filesOnDisk());
    }
}
