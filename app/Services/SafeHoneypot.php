<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Msurguy\Honeypot\Honeypot;

/**
 * Drop-in replacement for msurguy/honeypot's Honeypot service.
 *
 * Upstream (v1.4.0) issues the form timestamp with Crypt::encrypt() and checks it with
 * Crypt::decrypt(), which unserialize()s the decrypted payload. The `my_time` field is
 * attacker-controlled on public routes (POST /login, POST /user/register), so anyone who
 * holds APP_KEY could make the app unserialize arbitrary data.
 *
 * This subclass uses Laravel's non-serializing string API and only ever accepts an
 * integer timestamp. Nothing is unserialized.
 */
class SafeHoneypot extends Honeypot
{
    public function getEncryptedTime()
    {
        return Crypt::encryptString((string) time());
    }

    public function decryptTime($time)
    {
        if (! is_string($time) || $time === '' || strlen($time) > 1024) {
            return null;
        }

        try {
            $plain = Crypt::decryptString($time);
        } catch (\Throwable $e) {
            return null;
        }

        if (ctype_digit($plain)) {
            return (int) $plain;
        }

        // Tokens issued before this change carry a PHP-serialized integer ("i:1700000000;").
        // Parse that one shape with a regex so forms rendered before the deploy keep working,
        // without ever calling unserialize().
        if (preg_match('/^i:(\d{1,12});$/', $plain, $m)) {
            return (int) $m[1];
        }

        return null;
    }
}
