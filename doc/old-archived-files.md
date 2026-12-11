### List of removed, no longer maintained files in ActionApps

/modules/site/images/**enabled.gif**, /modules/site/images/**disabled.gif**  
The open and the crossed eye of the spot tree of the site editor (modules/site/index.php).  
_Replaced by images/ico-oko.svg and images/ico-disabled.svg, which the tree and its Hide/Show button use now. Removed 2026-12-11 - honzam_

/tests/Unit/Legacy/**SliceSettingsFormTest.php** - with AA_Slice::saveViewNodirect() and ViewDirect::sliceForbids()  
"Views only inside pages" of a slice: stored with the slice settings, switched by a button on the list of views, kept out of the form of the slice settings.  
_The setting is per view (a switch in each row of the list of views, or for marked views at once) and per site (settings of the site); a slice setting stored before is not read. That the slice settings form does not store it is in tests/Unit/Legacy/ObjectFormOwnerTest.php. Removed 2026-11-27 - honzam_

/src/Optimize/**RestoreBckTables.php**  
"Restore data from backup tables" - deleted every table that had a bck_ copy and renamed the copy to its name; also the button Restore of service/sql_update.php.  
_The database update no longer copies tables into bck_ ones - it changes them in place (src/Optimize/UpdateDbStructure.php) - so any bck_ table left is an old copy, and restoring it would throw away everything written since. Delete the old copies by the Optimize "Delete backup tables" (src/Optimize/DropBackupTables.php). Removed 2026-11-11 - honzam_

/tests/Unit/Legacy/**MetabaseCompareTest.php** - and the method AA_Metabase::compare() it tested (include/metabase.class.php)  
Whole-table comparison of the template and the live database: equal or not, by the CREATE TABLE of each table. UpdateDbStructure used it to decide which table to copy into a new one.  
_UpdateDbStructure changes a table in place now and compares column by column and index by index (UpdateDbStructure::changes(), tests/Unit/Optimize/UpdateDbStructureTest.php); compare() had no caller left. AA_Metabase::comparable() stays. Removed 2026-11-11 - honzam_

/include/**sql_parser.php**  
Lexer and LL(1) parser of the value of a search condition (SQL_Lex, TokenList, Syntax, SQL_Parser_Constants): words, "phrases", AND/OR/NOT and parentheses turned straight into the SQL of =, LIKE, RLIKE, LLIKE and XLIKE.  
_Replaced by AA\Search\QueryLexer and AA\Search\QueryExpression (src/Search/): the value is read once into a tree, which gives the same SQL (pinned by tests/Unit/Search/fixtures/query_sql_pins.php) and also decides over values already loaded (AA_Condition::matchesValues()), so the postfilter and the item form cannot read the value differently from the database. Removed 2026-11-11 - honzam_

/admin/**param_wizard.php**  
"Parameter Wizard" - a popup from the field page (input type, default, validation, insert, alias functions) and from the CSV import: a form for the parameters of the selected type that wrote them back into the text field of the opener, by position.  
_Replaced by the element <aa-params> right in the page (javascript/widgets/aa-params.js, definitions from AA\Util\Paramwizard): it keeps parameters by name when the type changes, and the alias functions and import actions show a help of the selected function. getParamWizardLink(), Paramwizard::getParamWizardArr() and the JS CallParamWizard() went with it. Removed 2026-11-10 - honzam_

/src/Manageraction/**Central_Optimize.php**, **Central_OptimizeType.php**, /tests/Unit/Legacy/**CentralOptimizeTypeTest.php**  
Actions of the Central list: one Optimize class (Update DB structure, Field duplicates - test or repair) or the whole sql_update on the selected AAs, all of them in the one request of the page, the reports shown at its end.  
_Replaced by the action "Optimize - run a test or repair..." (src/Manageraction/Central_OptimizeRun.php) and the page central/optimize.php: any Optimize class or the whole sql_update, run in the task queue an AA after another (src/Central/OptimizeRun.php), repair only where the test fails, the results kept with the run. A long update no longer outlives the page's request. Actionapps::doOptimize() and doOptimizeType() went with them - Actionapps::optimize() asks for both. Removed 2026-11-09 - honzam_

/misc/datovka/**datovka_conf.php**  
Settings of the data-box client behind {datovka}: the installations sharing one registration of the ISDS authentication service, the certificate and atsId of each environment, and the addresses of ISDS.  
_Belongs to the installation now, like include/config.php: git ignores it, so an update never overwrites the settings of a server; misc/datovka/datovka_conf.php.default is the template to copy. The addresses of ISDS moved into the code (AA\Isds\DatovkaConf::ATS), and AA runs without the file. Removed 2026-10-19 - honzam_

/src/Isds/Registry/**RegisterIndex.php**, /tests/Unit/Isds/Registry/fixtures/**LockedRegisterIndex.php**  
The record of the downloaded register of data boxes (sha256, size and time of the download), and the same with the record kept in memory, for the tests.  
_Renamed, not dropped: with the index of the register gone, the class keeps only the record of the download and is now AA\Isds\Registry\DownloadedRegister (src/Isds/Registry/DownloadedRegister.php), its stand-in for the tests MemoryDownloadedRegister (tests/Unit/Isds/Registry/fixtures/MemoryDownloadedRegister.php). Removed 2026-10-19 - honzam_

/src/Isds/Registry/**UnusableRegisterException.php**, /tests/Unit/Isds/Registry/**RegisterIndexTest.php**, /tests/Unit/Isds/fixtures/**FakeRegisterIndex.php**  
The register of data boxes could not be used in a request, so a mass sending told no recipients and sent nothing; the test of the index of the register (isds-seznam-ds-ovm.idx next to the downloaded register, which RegisterIndex made and read) and the stand-in register of the sending tests.  
_A mass sending no longer checks the boxes of its recipients against the register: it takes each box from the source slice as it stands. RegisterIndex keeps only the record of the download, which the page Data boxes from the register uses; an isds-seznam-ds-ovm.idx left in the upload directory is read by nothing and may be deleted. Removed 2026-10-19 - honzam_

/src/Import/Credential/**Secret.php**, **Store.php**, /tests/Unit/Import/Credential/**StoreTest.php**  
Keys of import sources: AA_APIKEY_* constants from config.php, wrapped in a Secret that cannot leak by accident; a key with a line break refused.  
_Moved, not dropped: the same classes are now AA\Credential\Secret and AA\Credential\Store (src/Credential/, tests/Unit/Credential/StoreTest.php), one key store for every part of AA. Removed 2026-10-16 - honzam_

/src/Central/**ManagerActionPolicy.php**, /tests/Unit/Central/**ManagerActionPolicyTest.php**  
When central/index.php and admin/aa_optimize.php let a Manager action or Empty trash run - a POST from this site, and a row button or Empty trash also by a GET link of the same page.  
_The Manager now takes actions and writing switches only by POST and refuses a request sent by a page of another site itself (Manager::performActions() with ResponderPolicy::isForeignBrowserRequest()), on every Manager page. Removed 2026-10-04 - honzam_

/central/**copyapp.php**, /src/Central/**TransferLink.php**, /tests/Unit/Central/**TransferLinkTest.php**  
"Copy an app between AAs" - a signpost that chose a source and a target AA and sent the admin to the install page of the target.  
_It only confused: a copy into another AA is "Install an app" there, with this AA as the source. Removed 2026-09-30 - honzam_

/**INSTALL**  
/doc/**install.html**, **install-1.html** … **install-8.html**, **install-3-old.html**  
Installation guide from 2000–2003 (RedHat 7, PHP 4, register_globals, SSI, LDAP setup) and a short plain-text pointer to it.  
_Outdated. Replaced by INSTALL.md (install from the git dist branch) and UPDATE.md (update, SVN → git). Removed 2026-09-19 - honzam_

/modules/module_TEMPLATE/**readme.txt**  
How to create a new module type (2002): add the type to the `$MODULES` array in include/constants.php, tables to doc/aadb.sql and sql_update.php3, language files to /include/.  
_Outdated - none of those places exists any more. Replaced by modules/module_TEMPLATE/README.md (module class found by AA_Moduleregistry, permission letters, module switcher, the four module pages, language section, Metabase schema, tests). Removed 2026-09-19 - honzam_

/modules/module_TEMPLATE/**util.php**  
Empty placeholder (2002) for module-specific functions.  
_Outdated pattern - new module code goes to classes in src/ (PSR-4 autoload), not to a util.php in the module directory. Removed 2026-09-19 - honzam_

/**ac1.php3**  
Shortcut for alerts confirmation to make the URL shorter (Location: $self/misc/alerts/unsubscribe.php3?id=$id)   
_No longer maintained. Removed 2025-08-13 - honzam

/**hiercons.php3**  
Show hierarchical constants  
_No longer maintained. It was unfunctional for some time already. Hierarchy now should be solved on slice level - withe related items. Removed 2022-08-19 - honzam (see older apc-aa branches to get the code)_

/**localurlpick.php**
/**localurlpick_navigator.php**
/**localurlpick_picker.php**
Local URL picker field tyupe - a tool for picking a URL from site - frames used
_Now implemented by LupWidget_


/misc/**forgotten_pwd.php**
/misc/**forgotten_pwd.php3**
Standalone "forgot your password" page - emailed an MD5 reset link.
_Orphan: nothing linked to it, and it relied on register_globals so it was already non-functional under PHP 8.2. The live forgotten-password flow is implemented as a template expansion in include/stringexpand.php (AA_Stringexpand\_\*::askForMail). Removed 2026-05-28 - honzam (see older apc-aa branches to get the code)_


/admin/**sumarize.php3**  
Generates a human readable output page that summarizes the slices on a system, compare slices and sync its settings  
_No longer maintained. Removed 2022-02-25 - honzam (see older apc-aa branches to get the code)_

/include/  
 .../extsess.php3                    - session management extension for AA  
 .../extsessi.php3                   - session management extension for AA  
  _No longer needed. Removed 2022-07-26 - honzam (see older apc-aa branches to get the code)_

  .../slicewiz.php  
  _No longer needed. Removed 2006-06-06 - honzam (see older apc-aa branches to get the code)_


/misc/**txt2fields**  
 .../txt2fields.pl                   - Replaces fields for a slice, based on a text file  
 .../fields2txt.pl                   - Exports field structure to text file, in a format that txt2fields.pl can use  
 .../list_fields.apc_member_survey  
 .../README  
  _No longer maintained. Removed 2021-01-19 - honzam (see older apc-aa branches to get the code)_

/misc/**email2slice**  
  .../email2slice.pl               - Parse an email message store it in a slice   
  .../readmail.pl  
  _No longer maintained. Removed 2021-01-19 - honzam (see older apc-aa branches to get the code)_

/misc/**mlx**  
  .../import.php                   - Import for MLX MultiLingual eXtension for ActionApps http://mimo.gn.apc.org/mlx
  .../notes.txt  
  _No longer maintained. Removed 2021-01-19 - honzam (see older apc-aa branches to get the code)_


/misc/**export_by_sql**   
  .../fill_export_tables.php3     - Allows to export a slice with all its content by using SQL   
  .../create_export_tables.sql    
  _No longer maintained. Removed 2021-01-19 - honzam (see older apc-aa branches to get the code)_     


/misc/**offline2slice**
  .../fillform.html                  
  .../Base64.class   
  .../delete_file.html   
  .../OffLine2Slice.class    
  .../OffLine2Slice.java  
  /offline.php3  
  Java based tool for sending prepared WDDX files from a local computer to ActionApps - AA/offline.php3
  Developed in the time of expensive dialup connection when it was too expensive to fill and edit the item form on the internet
  Files in  /misc/offline2slice was ment to be copied to user's computer  
  _No longer maintained. Removed 2021-01-29 - honzam (see older apc-aa branches to get the code)_     

/src/IO/DB/
  .../DB_MSSQL.php
  .../DB_ODBC.php
  .../DB_Oracle.php
  .../DB_PgSQL.php
  .../DB_mSQL.php
  .../DB_Sybase.php
  .../DB_OCI8.php
  PHPLib based database drivers for different databases - now replaced by PDO, which suppoerts prepared statements, transactions...
  _No longer maintained. Removed 2026-03-11 - honzam (see older apc-aa branches to get the code)_     

/misc/**mgettext**
  .../index.php                    - mgettext web UI (2003) for extracting _m() messages and generating lang files
  .../xmgettext.php                - extraction engine of the web UI
  .../translate.php                - web translation form
  .../createlogs.php               - helper of the web UI
  Replaced by misc/mgettext/cli.php + src/Lang/MsgExtractor.php + src/Lang/LangFile.php (UTF-8 masters, derived one-byte variants, "// ai" markers);
  _No longer maintained. Removed 2026-06-10 - honzam (see older apc-aa branches to get the code)_

/include/**lang**
  .../ru-utf8_*_lang.php (7 files)  - Russian UTF-8 language masters (alerts, links, news, output, param_wizard, polls, site)
  .../ru_*_lang.php (7 files)       - Russian windows-1251 one-byte variants
  Russian UI translation dropped (was 99% untranslated, no known install uses it); 'ru'/'ru-utf8' removed from AA\Util\Langs registry and AA\Lang\LangFile::HEADERS. Ukrainian (uk-utf8), Portuguese (pt-utf8) and Polish (pl-utf8) masters added instead.
  _No longer maintained. Removed 2026-06-12 - honzam (see older apc-aa branches to get the code)_

/admin/**tabledit.php**             - generic router that showed a TableView (GetTableView / GetMiscTableView) in the legacy tabledit CRUD editor
/include/**tableviews.php**         - GetTableView(): the polls_design / polls_design_edit table views
/include/**tv_misc.php**            - GetMiscTableView(): the email / wt / log / searchlog / fields table views
  Part of removing the legacy `tabledit` table editor. These entry points/configs were already superseded by AA\Manager pages and had no live menu links: polls designs -> modules/polls/designs.php (Poll menu, src/Module/Poll/Menu.php repointed); emails -> admin/aa_emails.php; wizard templates -> admin/aa_wizardtemplate.php; log -> admin/aa_log.php; searchlog -> admin/aa_searchlog.php. The `fields` view (raw `field` table editor) was an orphan superadmin tool - slice fields are edited via admin/se_fields.php. admin/rsstest.php was converted to AA\Manager (GetFeedManaged) in the same change. The tabledit CORE (include/tabledit.php, tabledit_util.php, tabledit_column.php, tabledit.css, tv_email.php) and doc/tabledit*.html stay until the Alerts module (modules/alerts/modedit.php) is migrated.
  _No longer maintained. Removed 2026-06-18 - honzam (see older apc-aa branches to get the code)_

/include/**tabledit.php**           - the tabledit CRUD engine (class tabledit)
/include/**tabledit_util.php**      - tabledit form processing: ProcessFormData(), TableInsert/Update/Delete(), triggers
/include/**tabledit_column.php**    - tabledit column rendering / value formatting
/**tabledit.css**                   - tabledit-only styles (.te_* + a redundant .scroller; .scroller_actual was already dead code)
/modules/alerts/**tableviews.php**  - GetAlertsTableView(): the Alerts modedit/acf/send_emails/email table views (+ dead FindAlertsUserPermissions, now-redundant AlertsModeditAfterInsert)
/include/**tv_email.php**           - GetEmailTableView(): email/email_edit views for the Alerts emails (alerts-only)
/include/**tv_common.php**          - SelectModule() + tabledit form attr/format globals (used only by tv_email)
/doc/**tabledit.html**
/doc/**tabledit_developer.html**    - tabledit user/developer documentation
  Final removal of the legacy `tabledit` table editor. The last consumer was the Alerts module, now migrated to the per-module admin convention: modules/alerts/modedit.php (rewritten, mirrors polls/links modedit - module ⋈ alerts_collection via include/modutils.php helpers), modules/alerts/emails.php (NEW - AA\Manager over `email`, scoped to the module - NOT the superadmin-global admin/aa_emails.php), modules/alerts/acf.php (NEW - alerts_collection_filter list/add/delete/reorder), modules/alerts/send.php (NEW - ShowCollectionAddOns sending UI). The two stray tabledit.css includes were dropped from admin/fileman.php and admin/search_replace.php (they used nothing from it; .scroller comes from the admin theme). composer dump-autoload regenerated to drop the stale 'tabledit' classmap entry.
  _No longer maintained. Removed 2026-06-23 - honzam (see older apc-aa branches to get the code)_

/javascript/**aajslib-src/**
Build sources of the aajslib JavaScript library (aajslib-common.js, the three
*-src.js variants, merge_common_js.sh).
_Not removed - moved to /dev/aajslib/ 2026-09-10 - honzam. `dev/` holds only build
inputs and can be deleted on a server (see INSTALL); the built files stay in
/javascript/. merge_common_js.sh now writes there explicitly._

/src/Optimize/**DatabaseStructure.php** - Optimize entry "Checks if all tables have right columns and indexes"
  A stub: test() ran SHOW CREATE TABLE over every table and always returned true, repair() did nothing, so the Optimize page (and the planned State Check page) showed it green whatever the schema looked like. Fully covered by src/Optimize/UpdateDbStructure.php, which really diffs every table against include/metabase_schema.php and rebuilds the differing ones.
  _No longer maintained. Removed 2026-09-11 - honzam (see older apc-aa branches to get the code)_

/misc/**optimize.php** - OPTIMIZE TABLE over the AA tables, fetched weekly over HTTP by the AA cron with `key=<first five characters of DB_PASSWORD>`
  The key was stored in `cron.params`, shown on admin/aa_cron.php and written into the web server's access log on every run. Replaced by the queue task src/Later/OptimizeTables.php (planned weekly from src/Later/ScheduleAaTasks.php, no HTTP, no key, work split into 30 s runs so it never blocks the queue). The cron row is removed by src/Optimize/RemoveAaCronEntries.php (2026-09-15; before that by RemoveOptimizeCronEntry.php, renamed from AddOptimizeCronEntry.php, which used to install it).
  _No longer maintained. Removed 2026-09-11 - honzam (see older apc-aa branches to get the code)_

/modules/links/**linkcheck.php** - hourly link validation, fetched over HTTP by the AA cron
  Had been failing on every run since AA\Util\Linkcheck moved to src/ (it still required the removed include/linkcheck.class.php). Replaced by the queue task src/Later/LinkcheckRun.php (planned hourly from src/Later/ScheduleAaTasks.php); Linkcheck::checking() itself is fixed in the same change (it read the row list instead of the row).
  _No longer maintained. Removed 2026-09-15 - honzam (see older apc-aa branches to get the code)_

/src/Optimize/**AddAlertsCronEntry.php**
/src/Optimize/**AddFeedingCronEntry.php**
/src/Optimize/**AddLinkcheckCronEntry.php**
/src/Optimize/**AddToexecuteCronEntry.php**
/src/Optimize/**RemoveOptimizeCronEntry.php** - sql_update optimizers that installed (or, the last one, removed) AA's own rows of the `cron` table
  All AA periodic jobs are queue tasks since 2026-09 (AA\Later\AlertsSweep, FeedsRun, LinkcheckRun, OptimizeTables, AA_Mysqlauth_Maintain; cron.php runs the queue itself through Toexecute::runQueue()), so nothing installs cron rows any more. The one class src/Optimize/RemoveAaCronEntries.php deletes whatever of those rows is left (.php3 and hand-renamed variants included); the `cron` table stays for the admin's own scripts. AddEmailTemplatesCronEntry.php stays - despite the name it installs the alerts e-mail templates, not a cron row.
  _No longer maintained. Removed 2026-09-15 - honzam (see older apc-aa branches to get the code)_

/images/**ico-user-xs.png**
/images/**ico-users-xs.png** - 16px person / people icons for the searchbar bookmark filters
  Dead since the searchbar redesign: the only rules loading them (`input[type="text"].aa-fiter-user`, `.aa-fiter-users` in admin-ecn.css) selected an input, while the class has always been rendered on the bookmark `<button class="aa-bm-name aa-fiter-user">` (include/searchbar.class.php). The button draws both icons as inline SVG data URIs, so nothing referenced the files.
  _No longer maintained. Removed 2026-09-15 - honzam (see older apc-aa branches to get the code)_

/misc/**phpThumb/** - phpthumb.class.php, phpthumb.functions.php, phpthumb.filters.php, phpthumb.bmp.php, phpthumb.gif.php, phpthumb.ico.php, phpthumb.unsharp.php, phpthumb.config.php, phpThumb.config.php.default, cache/index.php, cache/source/index.php, fonts/readme.txt, images/readme.txt - the phpThumb library copied into AA in 2007
  Left behind when phpThumb became a composer package in 2023 (honzito/phpthumb, installed to vendor/honzito/phpthumb): img.php loads it from there (AA_PHPTHUMB__DIR__), composer autoloads its class, and nothing included the copy any more - it only travelled with every install as dead, web-reachable code.
  _No longer maintained. Removed 2026-09-17 - honzam (see older apc-aa branches to get the code)_

/tests/Unit/Legacy/fixtures/**central_shims.php** - test stand-in for FrmChBoxEasy() from include/formutil.php, used by CentralDifferenceTest and CentralSynchronizeTest
  tests/Unit/fixtures/util_shims.php now loads the real include/util.php, which pulls in formutil.php, so the stand-in could never be declared any more. The shims clashed with the real files: whichever test loaded first made the other die with "Cannot redeclare function".
  _No longer maintained. Removed 2026-09-23 - honzam_

/central/include/**config.php** - example list of Central installs (`$ACTIONAPPS`) with sample superuser logins ('superuser1' / 'superpassword1' ...)
  Central reads its installs from the `central_conf` table since 2007, when synchronize.php and synchronize2.php switched to AA_Actionapps::getArray(); nothing included the file after that (every config.php include under central/ goes to the main include/config.php). It only shipped a credentials-shaped file in the web tree of every install.
  _No longer maintained. Removed 2026-09-23 - honzam_

/src/Manageraction/**Central_Sqlupdate.php** - Central → Manager actions "Update DB (sql_update) - dotest/update"
  Fetched `<AA>/service/sql_update.php?dbpw5=<first 5 characters of the DB password>&silent=1&fire=1&dotest|update=1`, so it never worked (the script needs the hand-set ACCESS_CODE, nobody read `dbpw5`) and it left a piece of the DB password in the target's access log. Replaced by src/Manageraction/Central_OptimizeType.php (same action ids Sqlupdate_Test / Sqlupdate_Update), which runs the target's own sql_update chain through the responder command Do_Optimize_Type with the stored Central login; the chain itself moved from service/sql_update.php to src/Optimize/Chain.php, which both use.
  _No longer maintained. Removed 2026-09-23 - honzam_

/misc/**filebrowser/** - KCFinder 3.12 (2014), the file browser and uploader of CKEditor 4 (browse.php, upload.php, integration/actionapps.php, js/, themes/, …)
  It checked no login (CheckAuthentication() returned true for everybody), so anyone could upload into IMG_UPLOAD_PATH, list, rename and move files there and make the server fetch any URL (act_dragUrl). Replaced by api/files.php (AA\Api\Controller\FilesController; who may upload what: AA\Upload\UploadPolicy) and the picker javascript/widgets/aa-filepicker.js, which TinyMCE (javascript/widgets/aa-richtext.js) uses. The session variable r_last_module_id, which told KCFinder the slice, went with it.
  _No longer maintained. Removed 2026-09-26 - honzam_

/include/**request.class.php** - only its class AA_Http (go(), _goJs(), request(), isHttps(), makeProtocolCompatible()) and the `use AA\Util\LastErrTrait` it needed; the file itself stays
  The last hand-written HTTP client of the core. It stood on file_get_contents(), answered false for anything that was not 2xx (a bad key, an empty credit and an outage all looked the same) and had no ceiling on a call - only 60 s per silent stretch. It also read an empty method plus any header as POST, so every {include:/local/path/} rendered for a visitor with a cookie went out as a POST. The transport is now AA\Http\Client on symfony/http-client; the contract with templates (_#status/_#errmsg, redirects followed, a body without Content-Type sent as a form) moved to AA\Expand\HttpInclude and the two helpers about the incoming request to AA\Util\Url. go() and _goJs() had no live caller - AA redirects only through go_url() (include/go_url.php); the last mention was commented out in src/IO/DB/DB_PDO.php since 2007. The characterization test of the deleted class (tests/Unit/Legacy/RequestClassHttpTest.php) was added and removed within the same series; the contract is still guarded by tests/Unit/Expand/HttpIncludeTest.php and tests/Unit/Legacy/StringexpandIncludeTest.php.
  _No longer maintained. Removed 2026-09-21 - honzam (see older apc-aa branches to get the code)_

/src/Doit/**RequestMonitor.php**, /misc/test/**request_monitor_results.php** - developer tool that recorded every admin request (page, GET, POST, cookies, session) into the non-standard table `tmp_request_monitor`, and a page that summarised which request variables the pages use
  Called from include/init_page.php before the login, so wherever the table existed it stored login passwords, session cookies and session contents in plain text (found 2026-10-15 in three production databases, written by the staging tree). It served only a one-off analysis (dropping the addslashes loop over $_REQUEST). No replacement; drop `tmp_request_monitor` where it exists.
  _No longer maintained. Removed 2026-10-15 - honzam_

/misc/file2slice/**importer.php**, /src/IO/Grabber/**CTK.php** - upload form for the daily ČTK news export (NewsML) of one newsroom and the grabber that stored its news into one hard-coded slice
  The form checked no login, so the import was open to anyone who knew the address. Replaced by an import of the slice (Slice Admin - Imports, source "ČTK news (XML file)", AA\Import\Source\CtkSource with the grabber AA\IO\Grabber\CtkNewsML): editors upload the file on the "Import from a file" page after login, the news already in the slice are skipped. The other scripts of misc/file2slice stay out of the distribution as before.
  _No longer maintained. Removed 2026-12-04 - honzam_

/dev/aajslib/**aajslib-vanilla-src.js** - an early snapshot of the aajslib functions (2023), meant to become the variant without jQuery
  Never built and never registered, and not vanilla either: 132 calls of `$()`, 14 of `$.post`/`$.ajax`. The real vanilla code is dev/aajslib/aajslib-common.js, which now holds every function of the library and is all that the built variants (javascript/aajslib-jquery.js, aajslib-legacy.js) contain besides Prototype in the latter.
  _No longer maintained. Removed 2026-12-04 - honzam_

/src/Import/Source/**CsvColumnsSetting.php**, /src/Import/**EditedAsText.php** - the setting "Columns" of the import source "CSV file at a URL" (lines `column = field id`, stored as JSON) and the interface of a setting shown in the form in another shape than stored
  The CSV source no longer takes its mapping from settings: its settings are the address and the delimiter, which column fills which field is set on the tab "Mapping to fields" of the import (the columns are read by a dry run). Stored `columns` and `key_column` of older imports are ignored, their mapping stays.
  _No longer maintained. Removed 2026-12-04 - honzam_

/javascript/**aajslib-legacy.js**, /dev/aajslib/**merge_common_js.sh** - the readable build of aa-jslib@1 (the AA functions and Prototype in one file, 292 kB) and the script that put it together
  Nothing loaded the readable file - pages get aajslib-legacy.min.js (also through aajslib.php and aajslib.php3); it was only the input of the minifier. dev/aajslib/build.sh (the renamed script) now makes the loaded files in one step: the AA functions are minified the same way for all versions and aa-jslib@1 gets Prototype added as the ready dev/aajslib/prototype-bundle.min.js. The copy of Prototype, Prototip and Control.Tabs in dev/aajslib/aajslib-legacy-src.js went too - the bundle is made from javascript/prototype/*.js and dev/aajslib/prototype-ext.js.
  _No longer maintained. Removed 2026-12-07 - honzam_
