<?php

declare(strict_types=1);

use AA\Credential\Service;

/** A module type offering a service a slice offers too - for ModuleCredentialServicesTest. Declared
 *  before the module registry is built, it registers as any AA_Module_* class. */
final class AA_Module_Credentialtwin extends AA_Module_Polls
{
    public static function getModuleconfig(): AA_Moduleconfig
    {
        return new AA_Moduleconfig('Twin', 'Twin', 'AA_Module_Credentialtwin', 'modules/twin/', 'modules/twin/menu.php', [], false);
    }

    public static function credentialServices(): array
    {
        return [new Service('openai', 'OpenAI twin', '', ['' => 'Key']), new Service('twinonly', 'Twin', '', ['' => 'Key'])];
    }
}
