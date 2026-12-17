<?php

namespace Modules\Core\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\AuditLog;
use Modules\Core\Models\Building;
use Throwable;

/**
 * Put `use Auditable;` on a model and every create / update / delete of it is written to core_audit_logs.
 * Optional on the model:
 *   protected array $auditExcept = ['some_column'];   // never logged (noise or secrets)
 *   public function auditBuildingId(): ?int            // when the building is not in a building_id column
 *
 * Changes made with the query builder (->update() on a query, DB::table) do not raise model events and are not logged.
 */
trait Auditable
{
    /** Columns that are never worth logging. */
    private const AUDIT_NOISE = ['updated_at', 'created_at', 'deleted_at', 'remember_token', 'password', 'two_factor_secret', 'two_factor_recovery_codes'];

    /** Fields tried in turn to name the record in the log. */
    private const AUDIT_LABELS = ['bill_no', 'receipt_no', 'lease_no', 'po_no', 'voucher_no', 'ticket_no', 'doc_no', 'payroll_no', 'name', 'title', 'code', 'unit_no', 'email'];

    public static function bootAuditable(): void
    {
        static::created(fn (Model $m) => self::writeAudit($m, 'created'));
        static::updated(fn (Model $m) => self::writeAudit($m, 'updated'));
        static::deleted(fn (Model $m) => self::writeAudit($m, 'deleted'));
        if (method_exists(static::class, 'restored')) {
            static::restored(fn (Model $m) => self::writeAudit($m, 'restored'));
        }
    }

    private static function writeAudit(Model $m, string $event): void
    {
        try {
            $skip = array_merge(self::AUDIT_NOISE, property_exists($m, 'auditExcept') ? $m->auditExcept : []);
            $old = $new = null;

            if ($event === 'created') {
                $new = self::auditClean($m->getAttributes(), $skip);
            } elseif ($event === 'updated') {
                $changes = self::auditClean($m->getChanges(), $skip);
                if ($changes === []) {
                    return;                                    // only noise changed
                }
                $new = $changes;
                $old = array_intersect_key(self::auditClean($m->getRawOriginal(), $skip), $changes);
            } elseif ($event === 'deleted') {
                $old = self::auditClean($m->getAttributes(), $skip);
            }

            $web = Auth::guard('web')->user();
            $tenant = $web ? null : Auth::guard('tenant')->user();
            $label = null;
            foreach (self::AUDIT_LABELS as $field) {
                if (filled($m->getAttribute($field))) {
                    $label = (string) $m->getAttribute($field);
                    break;
                }
            }

            AuditLog::create([
                'user_id' => $web?->getAuthIdentifier(),
                'actor' => $web ? null : ($tenant ? 'Tenant: '.$tenant->name : (app()->runningInConsole() ? 'system' : null)),
                'event' => $event,
                'subject_type' => $m::class,
                'subject_id' => $m->getKey(),
                'subject_label' => $label !== null ? mb_substr($label, 0, 150) : null,
                'building_id' => method_exists($m, 'auditBuildingId') ? $m->auditBuildingId()
                    : ($m instanceof Building ? $m->getKey() : $m->getAttribute('building_id')),
                'old_values' => $old,
                'new_values' => $new,
                'ip' => app()->runningInConsole() ? null : request()->ip(),
            ]);
        } catch (Throwable $e) {
            report($e);   // the audit trail must never break the real work
        }
    }

    /** @param  array<string, mixed>  $values
     * @param  list<string>  $skip
     * @return array<string, mixed>
     */
    private static function auditClean(array $values, array $skip): array
    {
        $out = [];
        foreach ($values as $k => $v) {
            if (in_array($k, $skip, true)) {
                continue;
            }
            $out[$k] = is_string($v) && mb_strlen($v) > 300 ? mb_substr($v, 0, 300).'…' : $v;
        }

        return $out;
    }
}
