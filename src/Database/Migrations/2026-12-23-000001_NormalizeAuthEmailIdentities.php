<?php

declare(strict_types=1);

namespace Jengo\Auth\Database\Migrations;

use CodeIgniter\Database\Migration;

class NormalizeAuthEmailIdentities extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('user_identities')) {
            return;
        }

        $rows = $this->db->table('user_identities')
            ->select('id, name')
            ->where('type', 'email_password')
            ->get()
            ->getResultArray();

        // Group ids by normalized email so duplicate rows are left untouched.
        $groups = [];
        foreach ($rows as $row) {
            $normalized = strtolower(trim((string) ($row['name'] ?? '')));
            if ($normalized === '') {
                continue;
            }

            $groups[$normalized][] = (int) $row['id'];
        }

        $now = date('Y-m-d H:i:s');

        foreach ($rows as $row) {
            $original   = (string) ($row['name'] ?? '');
            $normalized = strtolower(trim($original));

            if ($normalized === '' || $normalized === $original) {
                continue;
            }

            if (count($groups[$normalized] ?? []) > 1) {
                log_message(
                    'warning',
                    'Jengo Auth: duplicate email identities found for [{email}]. Resolve the duplicates before enabling case-insensitive emails.',
                    ['email' => $normalized]
                );
                continue;
            }

            $this->db->table('user_identities')
                ->where('id', $row['id'])
                ->update([
                    'name'       => $normalized,
                    'updated_at' => $now,
                ]);
        }
    }

    public function down(): void
    {
        // Irreversible: the original email casing is not stored.
    }
}
