<?php

namespace App\Concerns;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

trait ProfileValidationRules
{
    /**
     * Canonicalise the submitted email before the rules run.
     *
     * Fortify lower-cases the address on registration and on login
     * (`fortify.lowercase_usernames`); the profile form is the only write path
     * outside it. Storing the address verbatim there leaves an account whose
     * email no login spelling and no uniqueness check recognises as its own.
     */
    protected function prepareForValidation(): void
    {
        if (! $this instanceof Request) {
            return;
        }

        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => Str::lower(trim($email))]);
        }
    }

    /**
     * Get the validation rules used to validate user profiles.
     *
     * @return array<string, array<int, ValidationRule|Closure|array<mixed>|string>>
     */
    protected function profileRules(?int $userId = null): array
    {
        return [
            'name' => $this->nameRules(),
            'email' => $this->emailRules($userId),
        ];
    }

    /**
     * Get the validation rules used to validate user names.
     *
     * @return array<int, ValidationRule|Closure|array<mixed>|string>
     */
    protected function nameRules(): array
    {
        return ['required', 'string', 'max:255'];
    }

    /**
     * Get the validation rules used to validate user emails.
     *
     * @return array<int, ValidationRule|Closure|array<mixed>|string>
     */
    protected function emailRules(?int $userId = null): array
    {
        return [
            'required',
            'string',
            'email',
            'max:255',
            $this->uniqueEmailRule($userId),
        ];
    }

    /**
     * Reject an address that already belongs to another account.
     *
     * The stored column is compared in lower case, so a row written before
     * emails were canonicalised cannot be claimed a second time under a
     * different spelling. `Rule::unique` cannot express that: it compares the
     * column with the submitted value as it stands.
     *
     * @return Closure(string, mixed, Closure(string): void): void
     */
    private function uniqueEmailRule(?int $userId): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($userId): void {
            $taken = User::query()
                ->whereRaw('LOWER(email) = ?', [Str::lower((string) $value)])
                ->when($userId !== null, fn ($query) => $query->whereKeyNot($userId))
                ->exists();

            if ($taken) {
                $fail('validation.unique')->translate();
            }
        };
    }
}
