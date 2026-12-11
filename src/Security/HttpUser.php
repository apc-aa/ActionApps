<?php

declare(strict_types=1);

namespace AA\Security;

/**
 * The user name of an HTTP login. The web server gives the name it checked in REMOTE_USER; PHP fills
 * PHP_AUTH_USER on its own. A page that used a name the server did not give is noted in the log,
 * so it can be told which pages count on such a name.
 */
final class HttpUser
{
    /** log.type of such a page - selector allowed:name|reader|unknown:page */
    public const EVENT = 'HTTP_USER';

    /** the name PHP has and the web server did not give; '' when there is none */
    public static function unconfirmedName(): string
    {
        $name = (string) ($_SERVER['PHP_AUTH_USER'] ?? '');
        return ($name === (string) ($_SERVER['REMOTE_USER'] ?? '')) ? '' : $name;
    }

    /** Notes the page that used unconfirmedName() - never the name itself.
     *  @param ?bool $is_reader the page asked for the reader of that name: an active one exists or not; null - it took only the name */
    public static function noteUnconfirmed(?bool $is_reader = null): void
    {
        $use = match ($is_reader) {
            null  => 'name',
            true  => 'reader',
            false => 'unknown',
        };
        ProtectionLog::writeEvent(self::EVENT, true, $use, self::page());
    }

    /** the page asked for; of its query only the view id - view.php shows any view, the path alone would not tell which */
    private static function page(): string
    {
        $vid = $_GET['vid'] ?? '';
        return ProtectionLog::requested() . ((is_string($vid) && ctype_digit($vid) && (strlen($vid) < 10)) ? "?vid=$vid" : '');
    }
}
