<?php

declare(strict_types=1);

namespace Panel\Security;

final class Csrf
{
    public static function field(array $session): string
    {
        $token = htmlspecialchars($session['csrf_token'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<input type="hidden" name="csrf_token" value="' . $token . '">';
    }
}
