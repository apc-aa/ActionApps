<?php

declare(strict_types=1);

namespace AA\Central\Package;

use AA;
use AA\Central\Package\Model\Package;
use AA_Log;
use AA_Logentry_App;
use LogicException;
use RuntimeException;

/** AfterCommit on this AA.
 *
 *  Rights: \AA_Perm::addCreatedModule(), as for any new module; with no backend storing permissions it
 *  throws LogicException. Never undone: it runs after the commit. addPerm() writes without nohalt - a DB
 *  error there ends the request (the import stays).
 *
 *  The log entry: the rows AA_Log::write() makes, inserted with nohalt - AA_Log::write() die()s on a DB
 *  error, here a failed insert is an exception (a row of the report). */
final class AaAfterCommit implements AfterCommit
{
    /** log.type of the entry (AA_Log::TYPE_MAX) */
    public const EVENT = 'APP_INST';

    public function permissions(string $module, string $user): void
    {
        if (!AA::$perm->addCreatedModule($module, $user)) {
            throw new RuntimeException("the rights to the module $module were not stored");
        }
    }

    public function constantsChanged(): void
    {
        if (!function_exists('ConstantsChanged')) {
            throw new LogicException('include/util.php not loaded - ConstantsChanged() did not run');
        }
        \ConstantsChanged();
    }

    public function invalidatePagecache(string $module): void
    {
        AA::Pagecache()->invalidateFor($module);
    }

    public function logInstall(Package $package, array $modules): void
    {
        if (!AA_Log::isLogable(self::EVENT)) {
            throw new RuntimeException(self::EVENT . ' is not logged on this AA ($DO_NOT_LOG)');
        }
        $params = AA_Logentry_App::make($package->name, (string) $package->version, (string) ($package->source['url'] ?? ''))->serializeToString();
        foreach ($modules ?: [(string) constant('AA_ID')] as $selector) {
            $row = ['time' => (string) time(), 'user' => \AuthGetUid(), 'type' => self::EVENT, 'selector' => $selector, 'params' => $params];
            if (AA::Metabase()->doInsert('log', $row, 'nohalt') === false) {
                throw new RuntimeException("INSERT INTO log failed ($selector)");
            }
        }
    }
}
