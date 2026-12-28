<?php

declare(strict_types=1);

namespace EmailValidation\Laravel;

use EmailValidation\Client;
use EmailValidation\Exception\EmailValidationException;
use EmailValidation\Status;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Validation\Validator;
use Psr\Log\LoggerInterface;

/**
 * Checks one address with POST /v1/validate and decides whether it fails: one credit per completed check (unknown
 * results, malformed addresses and the sandbox test addresses are free), remembered in the cache by a hash of the
 * normalised address so a form sent again is not charged again. One validator asks once for an address, whatever comes
 * back: two rules on one field never pay twice.
 */
final class EmailChecker
{
    /** The statuses a rule may fail on (valid always passes). */
    public const FAILABLE = [Status::INVALID, Status::DISPOSABLE, Status::CATCH_ALL, Status::UNKNOWN];

    /** The message key when the check could not finish and the rule fails closed. */
    public const UNAVAILABLE = 'unavailable';

    /** Behind the status in the cache: the answer was not marked disposable. A `disposable` is kept as it is. */
    private const KEPT = '.3';

    /** The same, for an answer marked disposable. */
    private const KEPT_DISPOSABLE = '.3.disposable';

    /** A full mailbox and a `catch_all` may soon be another answer: kept this long at most, whatever `cache_ttl` says. */
    public const ASK_AGAIN_S = 86_400;

    /**
     * The API key of each checker, kept outside its properties so that no dump of a checker (var_dump, print_r,
     * Laravel's dump() and dd()) can show it.
     *
     * @var \WeakMap<self, string>|null
     */
    private static ?\WeakMap $keys = null;

    /** @var array<string, mixed> the `email-validation` config without `api_key` */
    private readonly array $config;

    /**
     * What came back for each address (by its cache key, never the address) while a validator lives: an answer, `unknown`
     * included, or null for a check that could not finish.
     *
     * @var \WeakMap<Validator, array<string, array{status: string, disposable: bool}|null>>
     */
    private readonly \WeakMap $asked;

    /**
     * @param array<string, mixed>        $config the `email-validation` config
     * @param \Closure(string): Client    $client builds the client for a key
     */
    public function __construct(
        #[\SensitiveParameter] array $config,
        private readonly Cache $cache,
        private readonly LoggerInterface $logger,
        private readonly \Closure $client,
    ) {
        $key = $config['api_key'] ?? null;
        unset($config['api_key']);
        $this->config = $config;
        $this->asked = new \WeakMap();
        self::$keys ??= new \WeakMap();
        if (is_string($key)) {
            self::$keys[$this] = $key;
        }
    }

    /** What a dump shows: the settings without the key, nothing of the cache, logger or client. @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['config' => $this->config + ['api_key' => isset(self::$keys[$this]) ? '[redacted]' : null]];
    }

    /** A checker is never serialised (it would have to carry the key). @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('email-validation: an EmailChecker cannot be serialised.');
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('email-validation: an EmailChecker cannot be unserialised.');
    }

    /**
     * Null when the value passes; else the message key: a failing status, or `unavailable`.
     *
     * @param list<string>|null $failOn    the statuses that fail (default: the config's `fail_on`, plus disposable
     *                                     when `block_disposable` is on); with disposable, an address that is marked
     *                                     so fails whatever its status
     * @param bool|null         $failOpen  whether a check that cannot finish passes (default: the config)
     * @param Validator|null    $validator the running validator: its rules share one check of an address
     */
    public function verdict(#[\SensitiveParameter] mixed $value, ?array $failOn = null, ?bool $failOpen = null, ?Validator $validator = null): ?string
    {
        $failOn = self::statuses($failOn ?? $this->defaultFailOn());
        if ($value === null) {
            return null; // empty is `required`'s decision
        }
        if (!is_string($value)) {
            return Status::INVALID;
        }
        $email = trim($value);
        if ($email === '') {
            return null; // empty is `required`'s decision
        }
        // clearly not an address: no request (the API would answer invalid for free, but the visitor waits less)
        if (!self::looksLikeAddress($email)) {
            return in_array(Status::INVALID, $failOn, true) ? Status::INVALID : null;
        }
        $noDisposable = in_array(Status::DISPOSABLE, $failOn, true);
        $answer = $this->answer($email, $failOpen ?? (bool) ($this->config['fail_open'] ?? true), $validator, $noDisposable ? $failOn : null);
        if ($answer === null) {
            return null;
        }
        if (in_array($answer['status'], [...$failOn, self::UNAVAILABLE], true)) {
            return $answer['status'];
        }

        return $noDisposable && $answer['disposable'] === true ? self::disposableMessage($answer['status']) : null;
    }

    /**
     * Null when the value is no disposable address; else the message key: `disposable`, `unavailable`, or `invalid` for
     * a value that is no address at all and for a disposable one that cannot receive email. The mark decides, whatever
     * the status: the API keeps `invalid` or `unknown` as the status of some addresses on disposable domains. An address
     * that cannot receive email but is not disposable passes: that is verdict()'s question. The two share one check.
     *
     * @param bool|null      $failOpen  whether a check that cannot finish passes (default: the config)
     * @param Validator|null $validator the running validator: its rules share one check of an address
     */
    public function disposableVerdict(#[\SensitiveParameter] mixed $value, ?bool $failOpen = null, ?Validator $validator = null): ?string
    {
        if ($value === null) {
            return null; // empty is `required`'s decision
        }
        if (!is_string($value)) {
            return Status::INVALID;
        }
        $email = trim($value);
        if ($email === '') {
            return null; // empty is `required`'s decision
        }
        if (!self::looksLikeAddress($email)) {
            return Status::INVALID;
        }
        if ($this->allowed($email)) {
            return null;
        }
        $answer = $this->answer($email, $failOpen ?? (bool) ($this->config['fail_open'] ?? true), $validator, []);
        if ($answer === null) {
            return null;
        }
        if ($answer['status'] === self::UNAVAILABLE) {
            return self::UNAVAILABLE;
        }

        return $answer['disposable'] === true ? self::disposableMessage($answer['status']) : null;
    }

    /** The message key for an address marked disposable: a mistyped domain can be marked too, so `invalid` asks for a typo. */
    private static function disposableMessage(string $status): string
    {
        return $status === Status::INVALID ? Status::INVALID : Status::DISPOSABLE;
    }

    /** False for what is clearly no address: no request is made for it. */
    private static function looksLikeAddress(#[\SensitiveParameter] string $email): bool
    {
        return strlen($email) <= 254 && preg_match('/^[^@\s]+@[^@\s]+$/u', $email) === 1;
    }

    /** Whether the domain is one of `allowed_domains`: exactly that domain, no subdomain. */
    private function allowed(#[\SensitiveParameter] string $email): bool
    {
        $domain = strrchr(self::normalise($email), '@');
        foreach ((array) ($this->config['allowed_domains'] ?? []) as $allowed) {
            if (is_string($allowed) && trim($allowed) !== '' && $domain === self::normalise('@' . ltrim(trim($allowed), '@'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The form under which two addresses count as one: trimmed, before the `@` A to Z in lower case, the domain in
     * lower case but for the letters that Unicode still gives new capitals.
     */
    public static function normalise(#[\SensitiveParameter] string $email): string
    {
        $text = trim($email);
        $at = strrpos($text, '@');
        $at = $at === false ? 0 : $at + 1;
        $name = strtr(substr($text, 0, $at), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
        $typed = substr($text, $at);
        $intl = class_exists(\Normalizer::class);
        $domain = $intl ? (string) \Normalizer::normalize($typed, \Normalizer::FORM_C) : $typed;
        $domain = preg_replace_callback(
            '/[^\x{0530}-\x{1DFF}\x{1F00}-\x{10FFFF}]+/u',
            static fn (#[\SensitiveParameter] array $typed): string => mb_strtolower($typed[0], 'UTF-8'),
            $domain === '' ? $typed : $domain,
        );
        if ($domain === null) {
            return $name . $typed . ' '; // no valid UTF-8
        }
        $loose = $intl ? !\Normalizer::isNormalized($domain, \Normalizer::FORM_C) : preg_match('/\p{M}/u', $domain) === 1;
        $own = $loose || str_contains($domain, "\u{03C2}");

        return $name . ($own ? $typed . ' ' : $domain);
    }

    /**
     * The answer a kept entry gives, or null: a plain `invalid` is asked for again where it may be. `disposable` is null
     * in an entry of an older version that did not keep the mark. What no version up to this one has written gives null.
     *
     * @return array{status: string, disposable: bool|null}|null
     */
    private static function fromKept(mixed $kept, #[\SensitiveParameter] string $email): ?array
    {
        foreach ([Status::VALID, Status::INVALID, Status::CATCH_ALL] as $status) {
            if ($kept === $status . self::KEPT || $kept === $status . self::KEPT_DISPOSABLE) {
                return ['status' => $status, 'disposable' => $kept === $status . self::KEPT_DISPOSABLE];
            }
        }
        // the forms up to 0.1.11; an `invalid.2` does not say whether the mark was looked at
        if ($kept === 'invalid.2' || $kept === 'invalid.2.disposable') {
            return ['status' => Status::INVALID, 'disposable' => $kept === 'invalid.2' ? null : true];
        }
        if ($kept === Status::INVALID && preg_match('/[Kk`].*@/s', $email) === 1) {
            return null;
        }

        return is_string($kept) && in_array($kept, [Status::VALID, ...self::FAILABLE], true)
            ? ['status' => $kept, 'disposable' => $kept === Status::DISPOSABLE ? true : null] : null;
    }

    /** The cache key of an address: a hash, never the address itself. */
    public function cacheKey(#[\SensitiveParameter] string $email): string
    {
        return 'email-validation:' . hash('sha256', $this->baseUrl() . '|' . self::normalise($email));
    }

    /**
     * The status and whether the address is marked disposable; `unavailable` (failed closed) or null (failed open).
     * Asked once per validator: a check that could not finish may still use its credit, so the next rule on the field
     * takes what came back and never asks again.
     *
     * @param list<string>|null $settled the statuses that settle the caller's question without the mark (null: every one);
     *                                   with any other, an answer kept without its mark is asked for again
     *
     * @return array{status: string, disposable: bool|null}|null
     */
    private function answer(#[\SensitiveParameter] string $email, bool $failOpen, ?Validator $validator, ?array $settled): ?array
    {
        $key = $this->cacheKey($email);
        $asked = $validator === null ? [] : ($this->asked[$validator] ?? []);
        $answer = $asked[$key] ?? self::fromKept($this->cache->get($key), $email);
        if ($answer !== null && $answer['disposable'] === null) {
            if ($settled === null || in_array($answer['status'], $settled, true)) {
                return $answer; // not noted for the validator: its next rule may need the mark
            }
            $answer = null;
        }
        if ($answer === null && !array_key_exists($key, $asked)) {
            $answer = $this->ask($email, $key, $failOpen);
        }
        if ($validator !== null) {
            $this->asked[$validator] = [$key => $answer] + $asked;
        }

        return $answer ?? ($failOpen ? null : ['status' => self::UNAVAILABLE, 'disposable' => false]);
    }

    /**
     * A new answer; null when the check could not finish, which is logged.
     *
     * @return array{status: string, disposable: bool}|null
     */
    private function ask(#[\SensitiveParameter] string $email, string $key, bool $failOpen): ?array
    {
        $apiKey = self::$keys[$this] ?? null;
        if (!is_string($apiKey) || trim($apiKey) === '') {
            return $this->unfinished($failOpen, ['code' => 'no_api_key']);
        }
        if ($this->baseUrl() === '') {
            // a base_url or EV_BASE_URL set but empty or blank: never the US default (the SDKs' rule base_url_empty)
            return $this->unfinished($failOpen, ['code' => 'base_url_empty']);
        }
        // https, or plain http to this machine only: never the key over plain http to another host (an EV_BASE_URL typo
        // or a planted value)
        if (preg_match('#^(?:https://|http://(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]+)?(?:/|\z))#', $this->baseUrl()) !== 1) {
            return $this->unfinished($failOpen, ['code' => 'base_url_not_https']);
        }
        try {
            $result = ($this->client)(trim($apiKey))->validate($email, timeout: (int) ($this->config['timeout'] ?? 5));
        } catch (\InvalidArgumentException|\TypeError|\ValueError) {
            // the SDK refused a setting (a key with a space in it, a client_timeout of 0): this check cannot finish, and
            // the exception (its message and its trace) is never logged or thrown on
            return $this->unfinished($failOpen, ['code' => 'bad_configuration']);
        } catch (EmailValidationException $e) {
            // the code, HTTP status and request id only, each in our own shape: never the address or the API's message
            return $this->unfinished($failOpen, [
                'code' => self::codeOf($e->errorCode, trim($apiKey)),
                'status' => $e->status,
                'request_id' => self::requestIdOf($e->requestId, trim($apiKey)),
            ]);
        }
        // an unknown result may be known a little later, and asking again is free: it is not kept (nor a status that
        // is not one of ours: it could quote anything, the key included)
        $disposable = $result->status === Status::DISPOSABLE || $result->disposable === true;
        if (in_array($result->status, [Status::VALID, Status::INVALID, Status::DISPOSABLE, Status::CATCH_ALL], true)) {
            $kept = $result->status . match (true) {
                $result->status === Status::DISPOSABLE => '',
                $disposable => self::KEPT_DISPOSABLE,
                default => self::KEPT,
            };
            $ttl = (int) ($this->config['cache_ttl'] ?? 3600);
            $soon = $result->status === Status::CATCH_ALL || $result->reason === 'mailbox_full';
            $this->cache->put($key, $kept, $soon ? min($ttl, self::ASK_AGAIN_S) : $ttl);
        }

        return ['status' => $result->status, 'disposable' => $disposable];
    }

    /**
     * Logs a check that could not finish; always null.
     *
     * @param array<string, mixed> $context
     */
    private function unfinished(bool $failOpen, array $context): ?array
    {
        $this->logger->warning(
            'email-validation: the address could not be checked; it was ' . ($failOpen ? 'accepted (fail open)' : 'refused (fail closed)'),
            $context,
        );

        return null;
    }

    /** True when `$text` holds 12 or more characters of the key in a row: such a value is never kept. */
    public static function sharesKey(string $text, #[\SensitiveParameter] string $key): bool
    {
        $run = 12;
        if (strlen($key) < $run) {
            return $key !== '' && str_contains($text, $key);
        }
        for ($i = 0; $i + $run <= strlen($key); ++$i) {
            if (str_contains($text, substr($key, $i, $run))) {
                return true;
            }
        }

        return false;
    }

    /** A request id of our shape (`req_` and letters or digits) that holds no run of the key, else null. */
    public static function requestIdOf(mixed $value, #[\SensitiveParameter] string $key): ?string
    {
        return is_string($value) && preg_match('/\Areq_[A-Za-z0-9]{1,60}\z/', $value) === 1 && !self::sharesKey($value, $key)
            ? $value : null;
    }

    /**
     * An error code of our shape (lowercase, digits and `_`) that holds no run of the key, else `unexpected_response`
     * (older SDK versions pass the request id and message of an answer as they came).
     */
    public static function codeOf(string $code, #[\SensitiveParameter] string $key): string
    {
        return preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $code) === 1 && !self::sharesKey($code, $key) ? $code : 'unexpected_response';
    }

    /** @return list<string> */
    private function defaultFailOn(): array
    {
        $statuses = $this->config['fail_on'] ?? [Status::INVALID];
        $statuses = is_array($statuses) ? array_values($statuses) : [Status::INVALID];
        if ((bool) ($this->config['block_disposable'] ?? false)) {
            $statuses[] = Status::DISPOSABLE;
        }

        return $statuses;
    }

    /**
     * @param array<mixed> $statuses
     *
     * @return list<string>
     */
    private static function statuses(array $statuses): array
    {
        foreach ($statuses as $status) {
            if (!in_array($status, self::FAILABLE, true)) {
                throw new \InvalidArgumentException(
                    'email-validation: a rule fails only on ' . implode(', ', self::FAILABLE) . '; got ' . var_export($status, true) . '.',
                );
            }
        }

        return array_values(array_unique($statuses));
    }

    /**
     * The US origin only when `base_url` is absent or null; '' when it is set but empty or blank (nothing is then sent:
     * base_url_empty), so an EU app whose EV_BASE_URL is empty never sends to the US.
     */
    private function baseUrl(): string
    {
        $url = $this->config['base_url'] ?? null;
        if ($url === null) {
            return 'https://api.email-validation.org';
        }

        return is_string($url) && trim($url) !== '' ? rtrim($url, '/') : '';
    }
}
