<?php

declare(strict_types=1);

namespace AA\Optimize;

use AA\IO\DB\DB_AA;
use AA\IO\ImportFile;
use AA_Slice;
use Files;

/** The file of an import lies in the upload directory of the slice, which the web server serves: the
 *  file waiting for its import, the copy a check reads, the file of a run in error. Each upload deletes
 *  the week-old ones of its slice; the files of a slice nobody uploads into any more - of an import
 *  deleted, a file never imported - are found only here. Every slice is looked at, imports or not, and
 *  only the names of the files are read. */
class CheckImportFiles extends AbstractOptimize
{
    public static function name(): string
    {
        return _m('Import files');
    }

    public static function description(): string
    {
        return _m('Lists the slices whose upload directory holds import files older than a week - uploaded files never imported, files of imports deleted or of runs in error.');
    }

    public static function types(): array
    {
        return [self::CHECK_EXTENDED];
    }

    public static function category(): string
    {
        return 'feeds';
    }

    public static function actions(): array
    {
        return ['test', 'repair'];
    }

    /** @return Finding[] */
    public function findings(): array
    {
        $findings = [];
        foreach (self::oldFiles(time()) as $slice => [$name, $count]) {
            $findings[] = new Finding(
                Finding::WARNING,
                _m('Import files older than a week lie in the upload directory of a slice'),
                count: $count,
                evidence: [[_m('Slice') => safe($name), _m('Files') => (string) $count]],
                advice: _m('Repair deletes them; a file still waiting for its import is then uploaded again.'),
                repairable: true,
                key: "old:$slice",
                place: $name,
            );
        }
        return $findings ?: [new Finding(Finding::OK, _m('No import file is older than a week'))];
    }

    /** Deletes the import files older than a week of the slices that have any - as an upload deletes them. */
    public function repair(): bool
    {
        $files = 0;
        foreach (self::oldFiles(time()) as $slice => [, $count]) {
            Files::deleteTmpFiles(ImportFile::PREFIX, AA_Slice::getModule((string) $slice));
            $files += $count;
        }
        $this->message(_m('Deleted %1 import files older than a week.', [$files]));
        return true;
    }

    /** @return array<string, array{string, int}> slice id => its name and the count of its import files older than a week */
    private static function oldFiles(int $now): array
    {
        $old  = [];
        $seen = [];
        foreach (DB_AA::select(['unpackid' => 'name'], 'SELECT LOWER(HEX(`id`)) AS unpackid, `name` FROM `module`', [['type', 'S']]) as $slice => $name) {
            $module = AA_Slice::getModule((string) $slice);
            // not Files::destinationDir() - it would make the directory of every slice
            $dir = ($module === null) ? false : realpath((string) $module->getUploadBase()['path']);
            if (($dir === false) || !is_dir($dir) || isset($seen[$dir])) {
                continue;
            }
            $seen[$dir] = true;
            $count      = 0;
            foreach (scandir($dir) ?: [] as $file) {
                $count += ImportFile::isWeekOld($file, $now) ? 1 : 0;
            }
            if ($count > 0) {
                $old[(string) $slice] = [(string) $name, $count];
            }
        }
        return $old;
    }
}
