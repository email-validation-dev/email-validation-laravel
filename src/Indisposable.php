<?php

declare(strict_types=1);

namespace EmailValidation\Laravel;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Validation\Validator;

/**
 * Fails a disposable (throwaway) address, checked live, one credit per completed check:
 *
 *     'email' => ['bail', 'required', 'email', new Indisposable()]
 *     'email' => ['bail', 'required', 'email', new Indisposable(failOpen: false)]
 *
 * The string rule `indisposable` does the same. To refuse addresses that cannot receive email too, for the same credit,
 * put `new ValidEmail()` beside it.
 */
final class Indisposable implements ValidationRule, ValidatorAwareRule
{
    /** The running validator: Laravel sets it right before each validate(), which lets it go. */
    private ?Validator $validator = null;

    /** The line of the app's own language files that names a disposable address, used when there is one. */
    private const APP_MESSAGE = 'validation.indisposable';

    /** @param bool|null $failOpen whether the address passes when the check cannot finish (default: config) */
    public function __construct(private readonly ?bool $failOpen = null)
    {
    }

    /** Changes nothing: there for forms that call it already. The live check needs no option for the mail servers. */
    public function inspectMxRecords(): static
    {
        return $this;
    }

    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    public function validate(string $attribute, #[\SensitiveParameter] mixed $value, Closure $fail): void
    {
        [$validator, $this->validator] = [$this->validator, null];
        $verdict = app(EmailChecker::class)->disposableVerdict($value, $this->failOpen, $validator);
        if ($verdict !== null) {
            $own = $verdict === 'disposable' && app('translator')->has(self::APP_MESSAGE);
            $fail($own ? self::APP_MESSAGE : EmailValidationServiceProvider::MESSAGES . $verdict)->translate();
        }
    }
}
