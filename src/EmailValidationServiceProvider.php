<?php

declare(strict_types=1);

namespace EmailValidation\Laravel;

use EmailValidation\Client;
use EmailValidation\Http\TransportInterface;
use EmailValidation\Status;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Factory;
use Illuminate\Validation\Validator;

/** Registers the config, the messages and the string rules `valid_email` and `indisposable` (auto-discovered). */
final class EmailValidationServiceProvider extends ServiceProvider
{
    /** This package's version (the download's composer.json carries it). */
    public const VERSION = '0.1.12';

    /** The translation namespace prefix of the messages. */
    public const MESSAGES = 'email-validation::validation.';

    /** The fallback message of `valid_email`, replaced by the message of the verdict (an app's own message wins). */
    private const PLACEHOLDER = 'email-validation::valid_email';

    /** The same for `indisposable`. */
    private const PLACEHOLDER_DISPOSABLE = 'email-validation::indisposable';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/email-validation.php', 'email-validation');
        $this->app->singleton(EmailChecker::class, static function (Application $app): EmailChecker {
            /** @var array<string, mixed> $config */
            $config = $app->make('config')->get('email-validation', []);
            $store = $config['cache_store'] ?? null;
            // the client factory holds only these, never the config (the key) or the app (whose config holds it)
            // only an absent or null base_url is the SDK's default (the US origin); a set but empty or blank one is never
            // turned into it (the checker sends nothing then: base_url_empty, and the SDK refuses '' too)
            $baseUrl = $config['base_url'] ?? null;
            $baseUrl = $baseUrl === null || is_string($baseUrl) ? $baseUrl : '';
            $timeout = $config['client_timeout'] ?? 8;
            // a transport bound in the container (a proxy, or a test's stub) replaces the built-in cURL one
            $transport = $app->bound(TransportInterface::class) ? $app->make(TransportInterface::class) : null;

            return new EmailChecker(
                $config,
                $app->make('cache')->store(is_string($store) && $store !== '' ? $store : null),
                $app->make('log'),
                static fn (#[\SensitiveParameter] string $key): Client => new Client(
                    apiKey: $key,
                    baseUrl: $baseUrl,
                    timeout: is_numeric($timeout) ? (float) $timeout : 0.0,
                    // a visitor is waiting: one attempt, never a retry
                    maxRetries: 0,
                    transport: $transport,
                ),
            );
        });
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__ . '/../lang', 'email-validation');
        $this->publishes([__DIR__ . '/../config/email-validation.php' => config_path('email-validation.php')], 'email-validation-config');
        $this->publishes([__DIR__ . '/../lang' => $this->app->langPath('vendor/email-validation')], 'email-validation-lang');

        $this->callAfterResolving('validator', function (Factory $factory): void {
            /** @var \WeakMap<Validator, array<string, string>> $verdicts the message key per attribute, per validator */
            $verdicts = new \WeakMap();
            $factory->extend(
                'valid_email',
                function (string $attribute, #[\SensitiveParameter] mixed $value, array $parameters, Validator $validator) use ($verdicts): bool {
                    $failOn = $parameters === [] ? null : array_values(array_map('trim', $parameters));
                    $verdict = $this->app->make(EmailChecker::class)->verdict($value, $failOn, validator: $validator);
                    if ($verdict === null) {
                        return true;
                    }
                    $verdicts[$validator] = [...($verdicts[$validator] ?? []), $attribute => $verdict];

                    return false;
                },
                self::PLACEHOLDER,
            );
            $factory->replacer(
                'valid_email',
                static function (string $message, string $attribute, string $rule, array $parameters, Validator $validator) use ($verdicts): string {
                    if ($message !== self::PLACEHOLDER) {
                        return $message; // the app's own message for this field or rule
                    }
                    $verdict = ($verdicts[$validator] ?? [])[$attribute] ?? Status::INVALID;

                    return $validator->getTranslator()->get(
                        self::MESSAGES . $verdict,
                        ['attribute' => $validator->getDisplayableAttribute($attribute)],
                    );
                },
            );
            // the last rule of a name wins in Laravel: one that is there already stays, so an update of this package never
            // sends the addresses of a form that uses another package's rule
            if (self::hasRule($factory, 'indisposable')) {
                return;
            }
            $factory->extend(
                'indisposable',
                function (string $attribute, #[\SensitiveParameter] mixed $value, array $parameters, Validator $validator) use ($verdicts): bool {
                    foreach ($parameters as $parameter) {
                        // `mx` changes nothing: the live check needs no option for the mail servers
                        if (strcasecmp(trim((string) $parameter), 'mx') !== 0) {
                            throw new \InvalidArgumentException('email-validation: indisposable takes no statuses; put valid_email beside it.');
                        }
                    }
                    $verdict = $this->app->make(EmailChecker::class)->disposableVerdict($value, validator: $validator);
                    if ($verdict === null) {
                        return true;
                    }
                    $verdicts[$validator] = [...($verdicts[$validator] ?? []), 'indisposable ' . $attribute => $verdict];

                    return false;
                },
                self::PLACEHOLDER_DISPOSABLE,
            );
            $factory->replacer(
                'indisposable',
                static function (string $message, string $attribute, string $rule, array $parameters, Validator $validator) use ($verdicts): string {
                    $verdict = ($verdicts[$validator] ?? [])['indisposable ' . $attribute] ?? Status::DISPOSABLE;
                    if ($verdict === Status::DISPOSABLE && $message !== self::PLACEHOLDER_DISPOSABLE) {
                        return $message; // the app's own message, which speaks of a disposable address
                    }

                    return $validator->getTranslator()->get(
                        self::MESSAGES . $verdict,
                        ['attribute' => $validator->getDisplayableAttribute($attribute)],
                    );
                },
            );
        });
    }

    /** Whether somebody has registered a rule of this name, in any of Laravel's three ways. */
    private static function hasRule(Factory $factory, string $name): bool
    {
        $names = (fn (): array => array_keys($this->extensions + $this->implicitExtensions + $this->dependentExtensions))->call($factory);

        return in_array($name, array_map(static fn (string $rule): string => Str::snake($rule), $names), true);
    }
}
