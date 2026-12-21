<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * DEC-024 — Preuve d'acceptation d'une version du contrat.
 *
 * `otp_code` ne doit jamais sortir de l'API : il est masque ici.
 */
class ContractAcceptance extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 'contract_version_id', 'contract_version', 'contract_hash',
        'otp_code', 'otp_sent_at', 'otp_verified_at', 'accepted_at',
        'channel', 'app_version',
    ];

    protected $hidden = ['otp_code'];

    protected $casts = [
        'user_id'             => 'integer',
        'contract_version_id' => 'integer',
        'otp_sent_at'         => 'datetime',
        'otp_verified_at'     => 'datetime',
        'accepted_at'         => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function contractVersion()
    {
        return $this->belongsTo(ContractVersion::class);
    }

    public function isAccepted(): bool
    {
        return $this->accepted_at !== null;
    }
}
