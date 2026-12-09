<?php

declare(strict_types=1);

namespace AA\Credential;

/**
 * The page Keys of services (admin/se_keys.php) of one module: what it shows of the keys the module
 * set for itself, and what it stores of a posted form. Never a key, only its end - and that only to
 * whom may manage them. Store checks the right on every write, so a request naming another service,
 * level or module changes nothing.
 *
 * The form: key[<vendor>][<context>] a new key ('-' stands for the context ''), forget[<vendor>] to
 * remove the keys, expires[<vendor>] YYYY-MM-DD or empty.
 */
final class KeyPage
{
    public const TOKEN = 'aa-keys';

    /** the name of the context '' in the form - PHP reads key[openai][] as a list */
    private const OWN_KEY = '-';

    /** @var \Closure(string): string */
    private readonly \Closure $user_name;
    /** @var \Closure(string): string */
    private readonly \Closure $module_name;

    /**
     * @param Scope                     $scope     of the module the page stands on - never from the request
     * @param list<Service>             $services  what the module offers (AA_Module::credentialServices())
     * @param string                    $uid       the logged-in user (AuthGetUid()) - never from the request
     * @param ?callable(string): string $user_name uid => name for people; perm_username() unless a test gives its own
     * @param ?callable(string): string $module_name module id => its name; AA_Module::getModuleName() unless a test gives its own
     */
    public function __construct(
        private readonly Scope $scope,
        private readonly array $services,
        private readonly string $uid,
        ?callable $user_name = null,
        ?callable $module_name = null,
    ) {
        $this->user_name   = ($user_name === null) ? static fn(string $uid): string => \perm_username($uid) : $user_name(...);
        $this->module_name = ($module_name === null) ? static fn(string $module_id): string => \AA_Module::getModuleName($module_id) : $module_name(...);
    }

    /** the name of the input of a key */
    public static function inputName(Service $service, string $context): string
    {
        return 'key[' . $service->vendor . '][' . (($context === '') ? self::OWN_KEY : $context) . ']';
    }

    /**
     * Stores what the form posted: only the services and keys the module offers, all keys of a service
     * together. An empty input changes nothing.
     *
     * @param array<mixed> $post
     * @return array{0: list<string>, 1: list<string>} what was done, what was refused - translated
     */
    public function handle(#[\SensitiveParameter] array $post): array
    {
        [$done, $refused] = [[], []];
        foreach ($this->services as $service) {
            $vendor = $service->vendor;
            if (!empty($post['forget'][$vendor])) {
                $why = Store::forget($this->scope, Level::Module, $vendor, $this->uid);
                if ($why === null) {
                    $done[] = _m('The key of %1 is removed', [$service->title]);
                } else {
                    $refused[] = "$service->title: $why";
                }
                continue;
            }
            $posted = (isset($post['key'][$vendor]) && is_array($post['key'][$vendor])) ? $post['key'][$vendor] : [];
            $keys   = [];
            foreach (array_keys($service->keys) as $context) {
                $value = $posted[($context === '') ? self::OWN_KEY : $context] ?? '';
                if ($value !== '') {
                    $keys[$context] = $value;   // no text is refused by Store
                }
            }
            if (!$keys) {
                continue;
            }
            $expires = self::date($post['expires'][$vendor] ?? '');
            $why = match (true) {
                count($keys) < count($service->keys) => _m('Enter all its keys together'),
                $expires === null                    => _m('The date of expiry is not YYYY-MM-DD'),
                default                              => Store::put($this->scope, Level::Module, $vendor, $keys, $this->uid, $expires),
            };
            if ($why === null) {
                $done[] = _m('The key of %1 is stored', [$service->title]);
            } else {
                $refused[] = "$service->title: $why";
            }
        }
        return [$done, $refused];
    }

    /**
     * What the page shows for each service - never a key. The text is not escaped.
     *
     * @return list<array{service: Service, here: bool, damaged: bool, text: string, hints: array<string, string>, expires: int}>
     */
    public function rows(): array
    {
        $may  = Store::mayManage($this->scope, Level::Module, $this->uid);
        $rows = [];
        foreach ($this->services as $service) {
            $state = Store::stateFor($this->scope, Level::Module, $service->vendor, array_keys($service->keys));
            $hints = [];
            foreach (array_keys($may ? $service->keys : []) as $context) {
                if (isset($state['hints'][Store::part($context)])) {
                    $hints[$context] = $state['hints'][Store::part($context)];
                }
            }
            $rows[] = ['service' => $service, 'here' => $state['here'], 'damaged' => $state['damaged'], 'text' => $this->text($service, $state, $hints), 'hints' => $hints, 'expires' => $state['expires']];
        }
        return $rows;
    }

    /**
     * @param array{here: bool, damaged: bool, changed_by: string, changed_at: int, expires: int, answers: ?Level} $state
     * @param array<string, string> $hints
     */
    private function text(Service $service, array $state, array $hints): string
    {
        if ($state['damaged']) {
            return _m('The stored key can not be read - enter it again');
        }
        if (!$state['here']) {
            [$level, $owner, $fails] = Store::answerFor($this->scope, $service->vendor, array_keys($service->keys)) ?? [null, '', false];
            return match (true) {
                // resolveFor() fails on it rather than take the key of another website or the server's
                ($level === Level::Site) && $fails => _m('Not set here - the key of the website %1 can not be read, so the service fails', [($this->module_name)($owner)]),
                $level === Level::Site             => _m('Not set here - the key of the website %1 is used', [($this->module_name)($owner)]),
                $level === Level::Install          => _m('Not set here - the key of the server is used'),
                default                            => _m('Not set'),
            };
        }
        $shown = implode(', ', array_map(static fn(string $context, string $hint): string => $service->keys[$context] . ' ' . $hint, array_keys($hints), $hints));
        $text  = ($shown === '') ? _m('Set here') : _m('Set here: %1', [$shown]);
        $text .= ' - ' . _m('changed %1 by %2', [date('Y-m-d H:i', $state['changed_at']), ($this->user_name)($state['changed_by'])]);
        return $state['expires'] ? $text . ', ' . _m('expires %1', [date('Y-m-d', $state['expires'])]) : $text;
    }

    /** unixtime of the start of the day; 0 - no date; null - not a date */
    private static function date(mixed $value): ?int
    {
        if ($value === '') {
            return 0;
        }
        $day = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        return (($day !== false) && ($day->format('Y-m-d') === $value)) ? $day->getTimestamp() : null;
    }
}
