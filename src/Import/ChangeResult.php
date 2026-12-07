<?php

declare(strict_types=1);

namespace AA\Import;

/**
 * What a change of the settings, the source or the mapping of a definition did (Service): CHANGED,
 * SAME (nothing to change, the open run goes on), STALE (the stored settings are no longer those the
 * form was made from), or the code of a refusal with its detail. The detail is the label of the
 * setting at fault (SETTINGS, SLICE), the problems of a mapping (MAPPING), the state in the way
 * (BUSY), or - for a failure of the source - its AA\IO\SourceFailure::$detail. New settings that
 * kept a mapping edited by hand are CHANGED with the detail MAPPING_KEPT, those of a source that gives
 * no mapping with MAPPING_BY_HAND, a change to such a source with MAPPING_EMPTIED, so the page can say so; a
 * reset that only dropped the mark of a mapping edited by hand is CHANGED with the detail MARK_ONLY.
 * A file staged for an import (Service::stageUpload()) is CHANGED with the check of it as $runId, or
 * with the detail NO_CHECK when a run in the way kept the check from starting.
 */
final class ChangeResult
{
    /** @param string $message the source's own words on settings it refused (SETTINGS), as Context::remarkText()
     *                         keeps them; plain text, escaped on output
     *  @param string $runId   the run the change started, which the page steps */
    public function __construct(public readonly string $code, public readonly string $detail = '', public readonly string $message = '', public readonly string $runId = '') {}

    public function done(): bool
    {
        return in_array($this->code, ['CHANGED', 'SAME'], true);
    }

    /** why not, in words, plain text; null when it was done */
    public function refusal(): ?string
    {
        return $this->done() ? null : Definition::refusal($this->code, $this->detail, $this->message);
    }
}
