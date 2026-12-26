<?php

namespace App\Privacy\Rules;

use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Sign-in sessions and password reset links. On the servers sessions live in Redis and expire by themselves; any in
 * the database, and reset links, are removed here once they are no longer valid.
 */
final class SignInSessions implements RetentionRule
{
    public function key(): string
    {
        return 'sessions';
    }

    public function data(): string
    {
        return __('Sign-in sessions and password reset links');
    }

    public function period(): string
    {
        return __('A session ends after :session without use; a reset link after :link', [
            'session' => Period::minutes($this->sessionMinutes()),
            'link' => Period::minutes($this->linkMinutes()),
        ]);
    }

    public function reason(): string
    {
        return __('They are only needed while you use them.');
    }

    public function apply(CarbonImmutable $now): int
    {
        return DB::table('sessions')->where('last_activity', '<', $now->subMinutes($this->sessionMinutes())->getTimestamp())->delete()
            + DB::table('password_reset_tokens')->where('created_at', '<', $now->subMinutes($this->linkMinutes()))->delete();
    }

    private function sessionMinutes(): int
    {
        return config()->integer('session.lifetime');
    }

    private function linkMinutes(): int
    {
        return config()->integer('auth.passwords.users.expire');
    }
}
