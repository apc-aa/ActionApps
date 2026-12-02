<?php

/**
 *
 * PHP version 8.2+
 *
 * LICENSE: This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program (LICENSE); if not, write to the Free Software
 * Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA
 *
 * @author    Honza Malik <honza.malik@ecn.cz>
 * @license   http://opensource.org/licenses/gpl-license.php GNU Public License
 * @copyright Copyright (C) 1999-2026 Association for Progressive Communications
 * @link      https://www.apc.org/ APC
 *
 */

declare(strict_types=1);

namespace AA\Mail;

use AA\Util\Langs;
use AA_Module;
use AA_Module_Site;

/** The order of the e-mail templates a module offers (admin/write_mail.php): its own first, then
 *  those of the modules it shares a site with, then the rest - a user with many modules, a superadmin
 *  above all, would otherwise pick among templates of unrelated webs with nothing to tell them apart.
 */
final class TemplateChoice
{
    /** The options for $module_id; which templates the user may use at all is the caller's business.
     *  @param list<array{id: int|string, description: string, owner: string}> $templates  as GetUserEmailRows() gives them
     *  @return array<int|string, string>  see options()
     */
    public static function forModule(array $templates, string $module_id): array
    {
        $sites = AA_Module::belongsToSites($module_id);
        $names = [];
        foreach (array_unique(array_column($templates, 'owner')) as $owner) {
            // no name: a template of no module or of one already removed
            $names[$owner] = AA_Module::getModuleName($owner) ?: _m('Other');
        }
        return self::options($templates, $module_id, $sites ? AA_Module_Site::getRelatedModules($sites, true, true) : [], $names);
    }

    /** @param list<array{id: int|string, description: string, owner: string}> $templates
     *  @param string[]              $site_modules  long ids of the modules of the sites of $module_id
     *  @param array<string, string> $names         owner (long module id) => its name, the caption of its group
     *  @return array<int|string, string>  options of getFrmSelectEasy(): '' = no template, then id => description;
     *                                     the templates of another module follow an AA_OPTGROUP key with its name
     */
    public static function options(array $templates, string $module_id, array $site_modules, array $names): array
    {
        $own    = [];
        $groups = [[], []];   // of the sites, then the rest: owner => [id => description]
        foreach ($templates as $template) {
            $owner = $template['owner'];
            if ($owner === $module_id) {
                $own[$template['id']] = $template['description'];
            } else {
                $groups[in_array($owner, $site_modules, true) ? 0 : 1][$owner][$template['id']] = $template['description'];
            }
        }
        // "+", not array_merge(): the keys are the template ids
        $options = ['' => ''] + $own;
        foreach ($groups as $group) {
            $captions = [];
            foreach (array_keys($group) as $owner) {
                $captions[$owner] = $names[$owner] ?? '';
            }
            Langs::sortLocale($captions);
            foreach ($captions as $owner => $caption) {
                $options['AA_OPTGROUP' . $owner] = $caption;
                $options += $group[$owner];
            }
        }
        return $options;
    }
}
