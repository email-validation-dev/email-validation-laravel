<?php

declare(strict_types=1);

namespace EmailValidation\Laravel;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Validation\Validator;

/**
 * Fails an address that cannot receive email:
 *
 *     'email' => ['required', 'email', new ValidEmail()]
 *     'email' => ['required', 'email', new ValidEmail(failOn: ['invalid', 'disposable'], failOpen: false)]
 *
 * The string rule `valid_email` (or `valid_email:invalid,disposable`) does the same.
 */
final class ValidEmail implements ValidationRule, ValidatorAwareRule
{
    /** The running validator: Laravel sets it right before each validate(), which lets it go. */
    private ?Validator $validator = null;

    /**
     * @param list<string>|null $failOn   the statuses that fail (default: config `fail_on`, plus disposable when
     *                                    `block_disposable` is on); catch_all and unknown pass unless listed; with
     *                                    disposable, an address marked so fails whatever its status
     * @param bool|null         $failOpen whether the address passes when the check cannot finish (default: config)
     */
    public function __construct(
        private readonly ?array $failOn = null,
        private readonly ?bool $failOpen = null,
    ) {
    }

    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    public function validate(string $attribute, #[\SensitiveParameter] mixed $value, Closure $fail): void
    {
        [$validator, $this->validator] = [$this->validator, null];
        $verdict = app(EmailChecker::class)->verdict($value, $this->failOn, $this->failOpen, $validator);
        if ($verdict !== null) {
            $fail(EmailValidationServiceProvider::MESSAGES . $verdict)->translate();
        }
    }
}
