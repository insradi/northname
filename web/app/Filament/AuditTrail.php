<?php

namespace App\Filament;

use App\Enums\StaffRole;
use App\Models\AuditLog;
use Carbon\CarbonInterface;
use Closure;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The audit trail on the admin's detail pages (P45): the latest entries about one record, newest first. Entries name
 * their record in the context (`order`, `payment`, `payment_request` by UUID, `domain` by name), and carry the
 * account, which keeps the look-up on an index.
 */
final class AuditTrail
{
    public const LIMIT = 25;

    /**
     * The trail as a section at the end of a detail page.
     *
     * @param  Closure  $rows  Given the page's `$record`, returns naming() or forAccount()
     */
    public static function section(Closure $rows): Section
    {
        return Section::make('Audit trail')
            ->description('The latest '.self::LIMIT.' entries, newest first. Never passwords, codes or keys.')
            ->schema([
                RepeatableEntry::make('audit_trail')
                    ->hiddenLabel()
                    ->state($rows)
                    ->schema([
                        TextEntry::make('when')->hiddenLabel(),
                        TextEntry::make('event')->hiddenLabel()->badge()->color('gray'),
                        TextEntry::make('by')->hiddenLabel(),
                        TextEntry::make('detail')->hiddenLabel()->columnSpan(2),
                    ])
                    ->columns(5)
                    ->placeholder('Nothing recorded yet.'),
            ])
            ->collapsible()
            ->columnSpanFull();
    }

    /**
     * @return list<array{when: string, event: string, by: string, detail: string}>
     */
    public static function naming(string $key, string $value, ?int $accountId): array
    {
        $query = AuditLog::query()->where('context->'.$key, $value);

        if ($accountId !== null) {
            $query->where('account_id', $accountId);
        }

        return self::rows($query, $key);
    }

    /**
     * @return list<array{when: string, event: string, by: string, detail: string}>
     */
    public static function forAccount(int $accountId): array
    {
        return self::rows(AuditLog::query()->where('account_id', $accountId), null);
    }

    /**
     * @param  Builder<AuditLog>  $query
     * @return list<array{when: string, event: string, by: string, detail: string}>
     */
    private static function rows(Builder $query, ?string $key): array
    {
        $rows = [];

        foreach ($query->with('user:id,email')->latest('id')->limit(self::LIMIT)->get() as $log) {
            $context = $log->getAttribute('context');
            $context = is_array($context) ? $context : [];

            // The record itself goes without saying on its own page.
            if ($key !== null) {
                unset($context[$key]);
            }

            $created = $log->getAttribute('created_at');
            // A staff member's role at the time (P55).
            $role = StaffRole::tryFrom((string) $log->getAttribute('actor_role'));

            $rows[] = [
                'when' => $created instanceof CarbonInterface ? $created->format('Y-m-d H:i') : '',
                'event' => $log->event,
                'by' => ($log->user->email ?? 'Northname').($role === null ? '' : ' ('.$role->getLabel().')'),
                'detail' => Str::limit(self::describe($context), 200, '…'),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<array-key, mixed>  $context
     */
    private static function describe(array $context): string
    {
        $parts = [];

        foreach ($context as $name => $value) {
            $text = is_scalar($value) || $value === null ? var_export($value, true) : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $parts[] = $name.': '.trim($text, "'");
        }

        return $parts === [] ? '-' : implode('; ', $parts);
    }
}
