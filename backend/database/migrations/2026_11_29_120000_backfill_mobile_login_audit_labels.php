<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rewrite historical audit_logs.action_label for mobile_login_* events so
 * each row names the specific target user (full name or email) and their
 * role code, instead of the generic '(COMPTABLE/ASSISTANT)' placeholder
 * written by earlier controller code.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('audit_logs')
            ->whereIn('action_type', ['mobile_login_requested', 'mobile_login_approved', 'mobile_login_rejected'])
            ->get(['id', 'action_type', 'user_id', 'entity_type', 'entity_id', 'after_data']);

        foreach ($rows as $row) {
            $targetUserId = null;

            if ($row->action_type === 'mobile_login_requested') {
                $targetUserId = $row->user_id;
            } else {
                $after = $row->after_data ? json_decode($row->after_data, true) : [];
                $targetUserId = $after['target_user_id'] ?? null;
            }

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

            DB::table('audit_logs')
                ->where('id', $row->id)
                ->update(['action_label' => $prefix.$label.$suffix]);
        }
    }

    public function down(): void
    {
        // No-op: we don't preserve the old labels.
    }
};
