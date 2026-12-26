<?php

use App\Support\Audit;

it('refuses to change or delete audit log entries', function () {
    $entry = Audit::record('test.event', null, ['note' => 'kept']);

    expect(fn () => $entry->update(['event' => 'changed']))->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class);

    expect($entry->fresh()?->event)->toBe('test.event');
});
