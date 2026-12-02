<?php

declare(strict_types=1);

namespace AA\IO\Grabber;

use AA\IO\SourceFailure;
use AA\IO\SourceRefused;
use AA_Content;
use AA_Value;
use ItemContent;
use SimpleXMLElement;

/**
 * News of the ČTK agency from its NewsML export: per NewsItem the source fields headline, city,
 * created (unix time) and body (HTML). The import's mapping puts them into fields of the slice.
 */
final class CtkNewsML extends XML
{
    /** markup of the ČTK web left around links; the text would carry it into the page */
    private const CTK_STRINGS = ['<span class="linkTagNoBg">', '<i class="icon-ico-arrow-up icon"/></span>'];

    public function __construct(string $file = '', string $direct_input = '')
    {
        parent::__construct($file, null, $direct_input);
    }

    public static function name(): string
    {
        return _m('ČTK news (NewsML)');
    }

    public static function description(): string
    {
        return _m('News exported from ČTK as a NewsML file');
    }

    public static function getClassProperties(): array
    {
        return array_intersect_key(parent::getClassProperties(), ['file' => true, 'direct_input' => true]);
    }

    /**
     * Parsed without network and without loading external entities, whatever the transport - the
     * file comes from a user.
     * @throws SourceRefused FILE when there is no XML or no NewsItem in it - a wrong file, not a failure of the code;
     *     SOURCE when the grabber got nothing to read
     */
    public function prepare(): void
    {
        if (($this->file === '') && ($this->direct_input === '')) {
            // loadData() would take '' for a URL
            throw new SourceRefused('SOURCE', 'No file to read');
        }
        $xml = self::parseQuietly(implode('', $this->getSources()), $at) ?? throw new SourceRefused('FILE', 'The file is not XML', $at);

        $this->_items = [];
        foreach ((isset($xml->NewsItem) ? $xml->NewsItem : []) as $item) {
            $this->_items[] = $item;
        }
        if (!$this->_items) {
            throw new SourceRefused('FILE', 'The file has no NewsItem', SourceFailure::NO_ITEMS);
        }
        reset($this->_items);
    }

    public function getItem(): ?AA_Content
    {
        if (false === ($news = current($this->_items))) {
            return null;
        }
        next($this->_items);

        $city = '';
        foreach (self::child($news, 'DescriptiveMetadata', 'Location', 'Property') ?? [] as $property) {
            if ((string) $property['FormalName'] === 'City') {
                $city = (string) $property['Value'];
            }
        }

        $body = '';
        foreach (self::child($news, 'ContentItem', 'DataContent', 'body', 'p') ?? [] as $p) {
            $body .= $p->asXML() . "\n";
        }

        $created = strtotime((string) self::child($news, 'NewsManagement', 'ThisRevisionCreated'));

        $item = new ItemContent();
        $item->setAaValue('headline', new AA_Value((string) self::child($news, 'NewsComponent', 'NewsLines', 'Headline'), 0));
        $item->setAaValue('city', new AA_Value(mb_strtoupper($city, 'UTF-8'), 0));
        $item->setAaValue('created', new AA_Value(($created === false) ? '' : (string) $created, 0));
        $item->setAaValue('body', new AA_Value(str_replace(self::CTK_STRINGS, '', $body), FLAG_HTML));
        return $item;
    }

    /** the element at the path, null when any step is missing - SimpleXML warns on a child of a missing one */
    private static function child(SimpleXMLElement $element, string ...$path): ?SimpleXMLElement
    {
        foreach ($path as $name) {
            if (!isset($element->$name)) {
                return null;
            }
            $element = $element->$name;
        }
        return $element;
    }
}
