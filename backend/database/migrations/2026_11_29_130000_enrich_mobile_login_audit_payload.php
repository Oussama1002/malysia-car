<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rewrite historical audit_logs for mobile_login_* events so each row
 *  - names the specific target user (full name or email) + role code in
 *    action_label instead of the generic '(COMPTABLE/ASSISTANT)' placeholder
 *  - carries a rich after_data payload (target_user, target_email,
 *    target_role, device_name, ip_address, decided_at/expires_at) so the
 *    audit detail drawer shows real information instead of a bare UUID.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('audit_logs')
            ->whereIn('action_type', ['mobile_login_requested', 'mobile_login_approved', 'mobile_login_rejected'])
            ->get(['id', 'action_type', 'user_id', 'entity_type', 'entity_id', 'after_data']);

        foreach ($rows as $row) {
            $after = $row->after_data ? (array) json_decode($row->after_data, true) : [];

            $targetUserId = $row->action_type === 'mobile_login_requested'
                ? $row->user_id
                : ($after['target_user_id'] ?? null);

            if (! $targetUserId) {
                continue;
            }

            $user = DB::table('users')->where('id', $targetUserId)->first(['first_name', 'last_name', 'email']);
            if (! $user) {
                continue;
            }

            $name = trim(($user->first_name ?? '').' '.($user->last_name ?? ''));
            $label = $name !== '' ? $name : $user->email;

            $role = DB::table('user_roles')
                ->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->where('user_roles.user_id', $targetUserId)
                ->value('roles.code');

            $suffix = $role ? ' ('.$role.')' : '';

            $prefix = match ($row->action_type) {
                'mobile_login_requested' => 'Demande de connexion mobile — ',
                'mobile_login_approved'  => 'Connexion mobile approuvée — ',
                'mobile_login_rejected'  => 'Connexion mobile refusée — ',
            };

            $req = $row->entity_id
                ? DB::table('mobile_login_requests')
                    ->where('id', $row->entity_id)
                    ->first(['device_name', 'ip_address', 'expires_at', 'decided_at'])
                : null;

            $newAfter = [
                'target_user' => $label,
                'target_email' => $user->email,
                'target_role' => $role,
                'device_name' => $req->device_name ?? null,
                'ip_address' => $req->ip_address ?? null,
            ];
            if ($row->action_type === 'mobile_login_requested') {
                $newAfter['expires_at'] = $req->expires_at ?? null;
            } else {
                $newAfter['decided_at'] = $req->decided_at ?? null;
            }

            DB::table('audit_logs')
                ->where('id', $row->id)
                ->update([
                    'action_label' => $prefix.$label.$suffix,
                    'after_data' => json_encode(array_filter($newAfter, fn ($v) => $v !== null && $v !== '')),
                ]);
        }
    }

    public function down(): void
    {
        // No-op: we don't preserve the old labels.
    }
};
