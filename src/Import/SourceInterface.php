<?php

declare(strict_types=1);

namespace AA\Import;

use AA\Util\NamedInterface;

/**
 * A pluggable data source of the import. It only describes and fetches: saving goes through the
 * run, and keys and the network only through Context - a source never reads a secret constant
 * or the global configuration itself. Optional abilities are separate interfaces (Checkable,
 * Probeable, Cataloged, CatalogAdoptable, Uploadable).
 *
 * A source must extend AbstractSource - core and installation sources (include/custom/<dir>/import/)
 * alike; Registry leaves out any other. Every method added here gets a default there: PHP reports
 * a missing method as a fatal error, not an exception, so a source of an installation that lacks
 * it would bring down the import pages, State Check and the queue step.
 */
interface SourceInterface extends NamedInterface
{
    /**
     * Settings of the source (slice ids, years, ...), never a secret. Each value is checked by the
     * validator of its property before it is stored; a slice id has SliceIdSetting, which also asks
     * the user's right to that slice. Only such checked ids and numbers may go into an expression the
     * source builds (a default mapping, a validation): free text goes there only through QuoteColons(),
     * or it would run as template code in the rights of the queue. QuoteColons() covers one round of
     * expansion only - free text never goes inside a command that expands its argument again
     * ({expand:...}, view parameters) nor where it could form an alias (_#...). A setting that names
     * slices or items is a SliceIdSetting, one id each: free text never goes where an id goes ({ids:},
     * {item:}, view or slice parameters), not even quoted, and a source never trims or cuts an id out
     * of a longer value. A default (AA_Property::setDefault()) must be what the source reads for a
     * blank setting: the import detail shows it for a setting never stored, and a setting saved at it
     * counts as unchanged. A bool setting has no default there - blank is off.
     * @return array<string, \AA_Property>
     */
    public static function getClassProperties(): array;

    /**
     * A required setting left blank is refused with SourceRefused('SETTINGS'): the definition then
     * reads as not set up, and a new one, created without settings, starts with an empty mapping
     * until its settings are saved. Any other throw on [] means the source cannot be created
     * (NO_MAPPING). The mapping of complete settings may still lack rows or a key: no run but a dry
     * one starts until the settings - or, for a MappingByHand source, the page - give them.
     * @param array<string, string> $settings
     */
    public static function fromSettings(array $settings): static;

    /**
     * Streams in the order of the run; their keys must stay the same between runs - the run
     * continues from a stored key.
     * @return iterable<Stream>
     */
    public function streams(): iterable;

    /**
     * Jobs of one stream in the order of the run, keys stable and unique within the run. A
     * generator may learn the further pages only from an answer.
     * @param ?string $known data version stored for the stream, only when importing changed data
     * @return iterable<Job>
     */
    public function jobs(Stream $stream, Context $ctx, ?string $known): iterable;

    /**
     * The mapping a new definition starts with, and what "reset mapping" brings back: rows, key,
     * store mode, validation, the expression after a stream and the filter.
     * The expressions are evaluated as templates in the queue: write them as constants of the source,
     * never build them from its settings or from the data it reads.
     */
    public function defaultMapping(): Mapping;

    /**
     * Keys the source needs - names only, one fact of the source: static, so neither its settings
     * nor an instance can change them. The right to change a definition and the keys a run gets
     * come from this one list, so they cannot disagree; whoever sets the settings never chooses
     * which key is sent.
     * @return list<array{vendor: string, context: string}>
     */
    public static function credentials(): array;

    /** Only a superadmin may add, change or delete an import from this source. Static, as
     *  credentials(): the right is decided before any instance exists. */
    public static function restricted(): bool;

    /** Bins (AA_BIN_* mask) the key looks for an item already stored in: a source that stores into
     *  holding, or whose items expire, finds them there instead of inserting them again. */
    public function keyBins(): int;

    /** a job is not started when less of the step is left */
    public function minJobSeconds(): int;

    /**
     * Jobs of one stream at most: past them the run takes the source for one handing out its jobs in a
     * cycle and skips the rest of the stream, and a step going on looks this far for the job it stopped
     * at - so each job must come without a request. Capped at RunCursor::MAX_JOBS.
     */
    public function maxJobsPerStream(): int;

    /** Largest answer the source takes: a download stops there, before the answer is held in memory.
     *  Context caps it at Context::MAX_BYTES_CAP. */
    public function maxBytes(): int;

    /** Seconds of silence before a request is given up: longer for a source that computes a big
     *  answer before it sends the first byte. Context caps it at Context::IDLE_SECONDS_CAP. */
    public function idleSeconds(): int;
}
