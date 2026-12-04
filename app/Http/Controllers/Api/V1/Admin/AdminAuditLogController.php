<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

// Read only: the trail of what admins changed
class AdminAuditLogController extends Controller
{
    use ApiHelpers;

    // GET /api/v1/admin/audit-logs?admin_id=&action=&table_name=&record_id=&from=2026-01-01&to=2026-01-31
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AuditLog::query()->orderByDesc('created_at')->orderByDesc('id');

        foreach (['admin_id', 'action', 'table_name', 'record_id'] as $field) {
            if ($value = $request->query($field)) {
                $query->where($field, (string) $value);
            }
        }

        if ($from = $request->query('from')) {
            $query->where('created_at', '>=', $from . ' 00:00:00');
        }

        if ($to = $request->query('to')) {
            $query->where('created_at', '<=', $to . ' 23:59:59');
        }

        $page = $query->paginate($this->perPage($request, 50));
        $this->attachAdminEmails($page->getCollection());

        return AuditLogResource::collection($page);
    }

    public function show(string $log): AuditLogResource
    {
        $model = AuditLog::findOrFail($log);
        $this->attachAdminEmails(collect([$model]));

        return new AuditLogResource($model);
    }

    private function attachAdminEmails($logs): void
    {
        $emails = User::query()->whereIn('id', $logs->pluck('admin_id')->filter()->unique())->pluck('email', 'id');

        foreach ($logs as $log) {
            $log->setAttribute('admin_email', $emails[$log->admin_id] ?? null);
        }
    }
}
