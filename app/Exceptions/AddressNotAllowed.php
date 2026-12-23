<?php

namespace App\Exceptions;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AddressNotAllowed extends ValidationException
{
    public static function because(string $message): self
    {
        return self::withMessages(['provider' => $message]);
    }

    public function render(Request $request): ?RedirectResponse
    {
        return $request->expectsJson()
            ? null
            : back()->withErrors($this->errors())->with('error', $this->getMessage());
    }
}
