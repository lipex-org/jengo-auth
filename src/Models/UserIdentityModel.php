<?php

declare(strict_types=1);

namespace Jengo\Auth\Models;

use CodeIgniter\Model;
use Jengo\Auth\Entities\UserIdentity;
use Jengo\Auth\Support\EmailNormalizer;

class UserIdentityModel extends Model
{
    protected $table            = 'user_identities';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = UserIdentity::class;
    protected $useSoftDeletes   = false;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'user_id',
        'type',
        'name',
        'secret',
        'secret2',
        'expires',
        'extra',
        'force_reset',
        'last_used_at',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /**
     * Find identity by type and name.
     */
    public function findByTypeAndName(string $type, string $name): ?UserIdentity
    {
        return $this->where('type', $type)->where('name', $name)->first();
    }

    /**
     * Find an email identity. Uses a case-insensitive lookup when the
     * case_insensitive_emails feature is enabled so legacy mixed-case rows match.
     */
    public function findByEmail(string $email, string $type = 'email_password'): ?UserIdentity
    {
        $email = trim($email);

        if (EmailNormalizer::isCaseInsensitive()) {
            return $this->where('type', $type)
                ->where('LOWER(name)', strtolower($email))
                ->first();
        }

        return $this->where('type', $type)
            ->where('name', $email)
            ->first();
    }
}
