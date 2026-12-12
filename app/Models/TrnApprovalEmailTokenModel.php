<?php

namespace App\Models;

// One row per email button (approve / reject). Only the SHA-256 of the token is stored; the raw token lives in the email.
// full-api (12-12-2026): lives in ess_transaction_api (moved there from hr_master_2026), the database api-ess reads when the
// emailed link is opened (/approval/{token}). The token is written after the trip commits (ApprovalEmailService), so it is never
// in the same transaction as the trip. See docs/sql/approval_email_token.sql.
class TrnApprovalEmailTokenModel extends ParentModel
{
    const UPDATED_AT = null;

    protected $connection = 'ess_transaction';

    protected $casts = [
        'revision' => 'integer',
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
    ];

    public function __construct(array $attributes = [])
    {
        parent::__construct();
        $this->fill($attributes);
        $this->table = 'approval_email_token';
    }

    public static function hash_token(string $token): string
    {
        return hash('sha256', $token);
    }
}
