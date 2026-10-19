<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * @mixin Model
 */
trait Auditable
{
    /**
     * Campos ignorados por defecto para evitar ruido en la auditoria.
     *
     * @var array<int, string>
     */
    protected array $defaultAuditIgnored = [
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    public static function bootAuditable(): void
    {
        static::created(function (Model $model): void {
            $new = static::filterAuditData($model, $model->getAttributes());

            if (empty($new)) {
                return;
            }

            static::audit('created', $model, null, $new);
        });

        static::updated(function (Model $model): void {
            $changes = $model->getChanges();

            if (empty($changes)) {
                return;
            }

            $old = array_intersect_key($model->getOriginal(), $changes);
            $new = $changes;

            $old = static::filterAuditData($model, $old);
            $new = static::filterAuditData($model, $new);

            // Evita logs vacios cuando solo cambian campos ignorados.
            if (empty($new)) {
                return;
            }

            static::audit('updated', $model, $old, $new);
        });

        static::deleted(function (Model $model): void {
            $old = static::filterAuditData($model, $model->getOriginal());

            static::audit('deleted', $model, $old, null);
        });
    }

    protected static function audit(
        string $action,
        Model $model,
        ?array $oldData = null,
        ?array $newData = null
    ): void {
        try {
            $companyId = $model->getAttribute('company_id')
                ?? auth()->user()?->company_id;

            AuditLog::create([
                'id' => (string) Str::uuid(),
                'company_id' => $companyId,
                'user_id' => auth()->id() ?? null,
                'action' => $action,
                'table_name' => $model->getTable(),
                'record_id' => static::resolveRecordId($model),
                'old_data' => $oldData,
                'new_data' => $newData,
                'ip' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);
        } catch (\Throwable $e) {
            // Nunca rompas la app por un log.
            report($e);
        }
    }

    protected static function filterAuditData(Model $model, ?array $data): ?array
    {
        if (! $data) {
            return $data;
        }

        $ignored = [];

        if (property_exists($model, 'defaultAuditIgnored')) {
            $ignored = array_merge($ignored, (array) $model->defaultAuditIgnored);
        }

        // Campos que el modelo puede excluir manualmente.
        if (property_exists($model, 'auditIgnore')) {
            $ignored = array_merge($ignored, (array) $model->auditIgnore);
        }

        $ignored = array_values(array_unique($ignored));

        return static::redactSensitiveData(collect($data)->except($ignored)->toArray());
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed>
     */
    protected static function redactSensitiveData(array $data): array
    {
        $sensitive = '/password|token|secret|private.?key|certificate|keystore|credential|authorization|refresh.?token|access.?token|pkcs12|p12|encrypted|ciphertext/i';

        foreach ($data as $key => $value) {
            if (preg_match($sensitive, (string) $key) === 1) {
                $data[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $data[$key] = static::redactSensitiveData($value);
            }
        }

        return $data;
    }

    protected static function resolveRecordId(Model $model): ?string
    {
        $key = $model->getKey();

        if ($key === null) {
            return null;
        }

        $value = (string) $key;

        // La columna record_id es UUID en la base de datos.
        return Str::isUuid($value) ? $value : null;
    }
}
