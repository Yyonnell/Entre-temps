<?php

namespace App\Support;

use Illuminate\Validation\Rules\Password;

/** Règles du mot de passe administrateur (création et réinitialisation). */
class AdminPassword
{
    /** @return array<int, mixed> */
    public static function rules(): array
    {
        return ['required', 'confirmed', Password::min(14)->letters()->numbers()];
    }
}
