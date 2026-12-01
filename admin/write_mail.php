<?php

/**
 * Form displayed in popup window sending emails to user/group_of_users
 *
 *
 *
 * PHP version 7.2+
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
 * @version   $Id$
 * @author    Jakub Adamek, Honza Malik <honza.malik@ecn.cz>
 * @license   http://opensource.org/licenses/gpl-license.php GNU Public License
 * @copyright Copyright (C) 1999, 2000 Association for Progressive Communications
 * @link      https://www.apc.org/ APC
 * @param $items[] - OLD VERSION : array of selected users (in reader management slice)
 * @param $chb[] - array of selected users (in reader management slice)
*/

use AA\Central\ResponderPolicy;
use AA\Mail\RepeatedBulkMail;
use AA\Mail\TemplateChoice;
use AA\Util\FormToken;
use AA\Util\InputVars;
use AA\Util\Langs;

require_once __DIR__ . "/../include/init_page.php";
require_once __DIR__ . "/../include/formutil.php";
require_once __DIR__ . "/../modules/alerts/util.php";
require_once __DIR__ . "/../include/varset.php";

const WRITE_MAIL_TOKEN = 'aa-write-mail';

try {
    // $chb - arr send to selected users
    $chb = InputVars::arrayPOST('chb');
    // array ( '' => 1, )
    // $aa_akce_all = InputVars::nonePOST('aa_akce_all'); // empty // not necessary
    // array ( '' => 1, )
    // $akce = InputVars::stringPOST('akce'); // alnum // not necessary
    // array ( '' => 1, )
    // $akce_param = InputVars::stringPOST('akce_param'); // empty // not necessary
    // array ( '' => 3, '/var/www/ht…' => 1, )
    $attachment1 = InputVars::stringPOST('attachment1'); // empty
    // array ( '' => 3, '/var/www/ht…' => 1, )
    $attachment2 = InputVars::stringPOST('attachment2'); // empty
    // array ( '' => 3, '/var/www/ht…' => 1, )
    $attachment3 = InputVars::stringPOST('attachment3'); // empty
    // array ( '<p>eeeeee</…' => 4, )
    $body = InputVars::stringPOST('body');
    // array ( 'h' => 3, 't' => 1, )
    $bodyhtml = InputVars::stringPOST('bodyhtml'); // alpha
    // array ( 'johny+f@ecn…' => 2, '' => 2, )
    $errors_to = InputVars::stringPOST('errors_to'); // empty
    // array ( 'testuser' => 2, 'AA_BIN_ACTI…' => 1, 'AA_ALL' => 1, )
    $group = InputVars::stringPOST('group');
    // array ( 'johny+f@ecn…' => 3, 'johny+ef@ec…' => 1, )
    $header_from = InputVars::stringPOST('header_from');
    // array ( 1 => 2, 0 => 2, )
    $html = InputVars::boolPOST('html');
    // array ( 'cz-utf8' => 2, 'en-utf8' => 2, )
    $lang = InputVars::stringPOST('lang');
    // array ( 'nothing' => 1, )
    $markedaction_select = InputVars::stringPOST('markedaction_select'); // alpha
    // array ( 'johny+f@ecn…' => 2, '' => 2, )
    $reply_to = InputVars::stringPOST('reply_to'); // empty
    // array ( 'Pošli' => 4, )
    $send = InputVars::boolPOST('send');
    // array ( 'johny+f@ecn…' => 2, '' => 2, )
    $sender = InputVars::stringPOST('sender'); // empty
    // array ( 'ee' => 2, 'eed' => 1, 'eedf' => 1, )
    $subject = InputVars::stringPOST('subject'); // alpha
    // array ( 4 => 2, '' => 1, 5 => 1, )
    $template_id = InputVars::intPOST('template_id'); // empty
    // array ( 'malik@sezna…' => 4, )
    $testemail = InputVars::stringPOST('testemail');
    $cancel = InputVars::boolPOST('cancel');
    $resend = InputVars::boolPOST('resend');
    $token  = InputVars::stringPOST('token');

    $Msg = InputVars::messageGETPOST();
} catch (Exception $e) {
    AA_Adminpageutil::pageParameterError($e);
}

$err = [];          // error array (Init - just for initializing variable
$queued  = false;   // a bulk send went to the queue - the page hides the form, so it is not sent twice
$earlier = null;    // the same email already sent to the same group

$searchbar = new AA_Searchbar(AA::$module_id);   // mainly for bookmarks
$items     = $chb;

//if ( IfSlPerm(PS_EDIT_ALL_ITEMS) ) {
//    MsgPage(_m("You do not have permission to send mails from this slice: ").AA_Slice::getModuleName($slice_id));
//    exit;
//}

// Allow to use current slice data without slice_pwd
AA_Credentials::singleton()->loadFromSlice(AA::$module_id);

$slice       = AA_Slice::getModule(AA::$module_id);

$templates      = GetUserEmailRows("user template");
$user_templates = array_column($templates, 'description', 'id');

if (!$send) {               // for the first time - directly from item manager
    $sess->register('r_wm_state');
    unset($r_wm_state);       // clear if it was filled
    $r_wm_state['items'] = $items;
    $lang = \AA\Util\Langs::currentLang();
    $html = 1;
} else {
    $items     = $r_wm_state['items'];  // session variable holds selected items fmom item manager
    // we really want to send email - so store template
    do {
        // a sent email cannot be recalled - only from the form of this page
        if (ResponderPolicy::isForeignBrowserRequest($_SERVER) || !FormToken::checkPost(WRITE_MAIL_TOKEN, $token, $_SERVER)) {
            $err['token'] = MsgErr(_m('The form has expired; reload the page and try again.'));
            break;
        }
        // --- write the e-mail template to the table ---
        $description     = date('Y-m-d H:i:s') . ', ' . AuthGetUid();
        $type            = 'bulk email';
        ValidateInput("subject", _m("Subject"), $subject, $err, true, "text");
        ValidateInput("body", _m("Body"), $body, $err, true, "text");
        ValidateInput("header_from", _m("From (email)"), $header_from, $err, true, "text");
        ValidateInput("reply_to", _m("Reply to (email)"), $reply_to, $err, false, "text");
        ValidateInput("errors_to", _m("Errors to (email)"), $errors_to, $err, false, "text");
        ValidateInput("sender", _m("Sender (email)"), $sender, $err, false, "text");
        ValidateInput("lang", _m("Language (charset)"), $lang, $err, false, "text");
        ValidateInput("html", _m("Use HTML"), $html, $err, false, "number");
        ValidateInput("template_id", _m("Email template"), $template_id, $err, false, "number");

        $attachs = [];
        foreach (['attachment1', 'attachment2', 'attachment3'] as $attach) {
            $uploadvar = $attach . 'x';
            if ($_FILES[$uploadvar]['name'] != '') {
                $dest_file = Files::uploadFile($uploadvar, Files::destinationDir($slice));

                if ($dest_file === false) {   // error
                    $err[] = Files::lastErrMsg();
                } else {
                    $$attach = $dest_file;
                }
            }
            if ($$attach) {
                $attachs[] = $$attach;
            }
        }

        $attachments = ParamImplode($attachs);

        if (count($err)) {
            break;
        }

        if ((string) $group === "sel_item") {
            $sel = "LIST";
            $sel_description = ' - ' . _m("Manually selected");
        } elseif ((string) $group === "testuser") {
            $sel = "TEST";
            $sel_description = " - ($testemail)";
        } else {
            $sel = get_if($group, "0");  // bookmarks groups are identified by numbers
            $sel_description = ' - ' . _m('Filter') . " $sel";
        }

        $email = [
            'description'     => $description,
            'subject'         => $subject,
            'header_from'     => $header_from,
            'reply_to'        => $reply_to,
            'errors_to'       => $errors_to,
            'sender'          => $sender,
            'lang'            => $lang,
            'type'            => $type,
            'attachments'     => $attachments,
            'owner_module_id' => AA::$module_id,
            'html'            => $html,
        ];

        // only a template the form offers - the others belong to modules the user has no role in
        if ($template_id && isset($user_templates[$template_id]) && !($mailtemplate = new AA_Mailtemplate((int) $template_id))->isEmpty()) {
            $email['body'] = str_replace(['_#BODYTEXT','_#SUBJECT_'], [$body, $subject], $mailtemplate['body']);
        } else {
            $email['body'] = $body;
        }

        if (!$resend && ($sel !== 'TEST') && ($earlier = RepeatedBulkMail::lastSend(AA::$module_id, AuthGetUid(), $sel, $subject, $email['body'], time() - 86400))) {
            $Msg = MsgErr(_m("This email (the same subject and text) already went to the same group on %1, to %2 recipients. If it should go out once more, tick \"%3\" and send it.", [date('Y-m-d H:i', $earlier['time']), $earlier['users'], _m('Send again')]));
            break;
        }

        $mail_id = AA::Metabase()->doInsert('email', $email);  // get mail template id - last_insert_id

        if (!ctype_digit((string) $mail_id)) {
            $err["mail"] = MsgErr(_m("No template set (which is strange - template was just written to the database)"));
            break;
        }

        // --- send emails
        if ($sel === 'TEST') {
            $mails_to    = explode(',', $testemail);
            $mails_sent  = AA_Mail::sendTemplate($mail_id, $mails_to);
            $users_count = count($mails_to);
            $Msg         = MsgOk(_m("Email successfully sent (Users: %1, Emails sent (valid e-mails...): %2, template id: %3)", [$users_count, $mails_sent, $mail_id]));
        } else {
            // get reader's zids
            $zids = getZidsFromGroupSelect($group, $items, $searchbar);
            if ((string) $group === 'sel_item') {
                // picked ids come with the request; the bins and stored searches are queried in this slice already
                $zids = $zids->itemFilter([AA::$module_id]);
            }
            // the following functionality could be extended by adding third
            // parameter $recipient (for testing e-mail)
            $mails_sent  = AA_Mail::sendToReader($mail_id, $zids, AA::$module_id);
            $users_count = $zids->count();
            $queued      = ($users_count > 0);
            $Msg         = $queued
                ? MsgOk(_m("The email is queued for %1 recipients. AA sends it in the background, so the first copies may take several minutes to arrive.", [$users_count]) . ' ' . _m("You can close the window and log out; it does not stop the sending."))
                : MsgErr(_m("The selected group has no recipients - nothing was sent."));
        }
        $resend = false;    // a next send asks again

        AA_Log::write("EMAIL_SENT", $sel, new AA_Logentry_Em(['mail_id' => $mail_id, 'users' => $users_count, 'sent' => $mails_sent]));
        // remove temporary email template from database
        if (!AA::Metabase()->doUpdate('email', ['id' => $mail_id, 'description' => $description . $sel_description . " - $mails_sent/$users_count"])) {
            $err["DB"] = MsgErr(_m("Can't update email template"));
            break;    // not necessary - we have set the halt_on_error
        }
    } while (false);
}

$apage = new AA_Adminpageutil();
$apage->setTitle(_m("Bulk Email Wizard"));
$apage->setSubtitle(_m("Write email to users"));
$apage->setForm();

$apage->addRequire('aa-jslib@3');    // came along with CKEditor before
$apage->addRequire('aa-richtext@1');
// IncludeManagerJavascript() - start
// $apage->addRequire(get_aa_url('javascript/aajslib.php', ['v'=>AA_JS_VERSION] ));  // already loaded with ckeditor
$apage->addRequire(get_aa_url('javascript/manager.min.js', ['v' => AA_JS_VERSION]));
// IncludeManagerJavascript() - end
$apage->addRequire(get_aa_url('javascript/inputform.min.js', ['v' => AA_JS_VERSION]));

// removed - maybe we will have to put it back
//  <link rel="StyleSheet" href="'.AA_INSTAL_PATH.'tabledit.css"  title="TableEditCSS">
// echo getHtmlareaJavascript($slice_id);

$apage->printHead($err, $Msg);

if ($queued) {
    // closed: the filled form with its Send button right under the message invited a second send
    echo '<details class="aa-page-section"><summary><h2 class="aa-tab-title">' . _m('Send this email to other recipients') . '</h2></summary>';
}
echo '
  <form name="mailform" method="post" enctype="multipart/form-data">';
echo FormToken::field(WRITE_MAIL_TOKEN);


FrmTabCaption((is_array($items) ? _m("Recipients") : (_m("Stored searches for ") . $slice->getName())));

$messages['view_items']     = _m("View Recipients");
$messages['selected_items'] = _m('Selected users');
$additional[]               = ['text' => '<input type="text" name="testemail" value="' . safe($testemail) . '" size="80"> ' . _m('Test email address(es)'), 'varname' => 'testuser'];

FrmItemGroupSelect($items, $searchbar, $group, 'users', $messages, $additional);

FrmTabSeparator(_m('Write the email'));

FrmInputText('subject', _m('Subject'), $subject, 254, 80, true);
//FrmTextarea(   'body',        _m('Body'),              $_POST['body'],         20, 80, true, '', '', '', true);  // enable rich text area

if ($user_templates) {
    // getFrmSelectEasy(): the templates of other modules go under the name of their module;
    // an id that is not offered would show as an option of its own
    $template_select = getFrmSelectEasy('template_id', TemplateChoice::forModule($templates, AA::$module_id), isset($user_templates[$template_id]) ? $template_id : '', ['aria-label' => _m('Email template')]);
    FrmStaticText(_m('Email template'), $template_select, '', '', false);
}

FrmTextarea('body', _m('Body'), $body, 30, 80, true, '', '', '', true);  // enable rich text area
FrmInputEmail('header_from', _m('From (email)'), $_POST['header_from'], 254, 80, true);
FrmInputEmail('reply_to', _m('Reply to (email)'), $_POST['reply_to'], 254, 80);
FrmInputEmail('errors_to', _m('Errors to (email)'), $_POST['errors_to'], 254, 80);
FrmInputEmail('sender', _m('Sender (email)'), $_POST['sender'], 254, 80);
FrmInputSelect('lang', _m('Language (charset)'), Langs::getNames(), $_POST['lang'] ?: $slice->getLang(), true);
FrmInputSelect('html', _m('Use HTML'), [_m('no'), _m('yes')], $_POST['html'], true);
FrmInputFile('attachment1', _m("Attachment 1"), $attachment1, false, "*/*");
FrmInputFile('attachment2', _m("Attachment 2"), $attachment2, false, "*/*");
FrmInputFile('attachment3', _m("Attachment 3"), $attachment3, false, "*/*");
if ($earlier || $resend) {
    FrmInputChBox('resend', _m('Send again'), $resend);
}


FrmTabEnd([
    'send' => ['type' => 'submit', 'value' => _m('Send'), 'once' => true],
    'close' => ['type' => 'button', 'value' => _m('Close'), 'add' => 'onclick="window.close()"'],
]);

// list selected items to special form - used by manager.min.js to show items (recipients)
echo "\n  </form>";
if ($queued) {
    echo '</details>';
}
FrmItemListForm($items);

//$form = AA_Mail::getNewForm($slice_id);
//echo $form->getObjectEditHtml();

$apage->printFoot();
