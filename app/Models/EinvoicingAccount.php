<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The Factus account of a tenant (optional "einvoicing" module). Factus
 * issues API credentials per NIT, so each tenant keeps its own; only the
 * super admin sets them, and they never leave the server.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $environment
 * @property string|null $client_id
 * @property string|null $client_secret
 * @property string|null $username
 * @property string|null $password
 * @property string $mode
 * @property \Illuminate\Support\Carbon|null $automatic_since
 * @property bool $is_vat_responsible
 * @property string $zero_rate_vat
 * @property int|null $credit_note_range_id
 * @property \Illuminate\Support\Carbon|null $verified_at
 */
class EinvoicingAccount extends Model
{
    /** @use HasFactory<\Database\Factories\EinvoicingAccountFactory> */
    use BelongsToTenant, HasFactory;

    public const ENVIRONMENTS = ['sandbox', 'production'];

    /** Every completed sale gets an invoice, or only those the business asks for. */
    public const MODES = ['automatic', 'on_request'];

    protected $fillable = [
        'mode',
        'is_vat_responsible',
    ];

    protected $hidden = [
        'client_id',
        'client_secret',
        'username',
        'password',
    ];

    protected $casts = [
        'client_id' => 'encrypted',
        'client_secret' => 'encrypted',
        'username' => 'encrypted',
        'password' => 'encrypted',
        'is_vat_responsible' => 'boolean',
        'credit_note_range_id' => 'integer',
        'verified_at' => 'datetime',
        'automatic_since' => 'datetime',
    ];

    public function hasCredentials(): bool
    {
        return filled($this->client_id) && filled($this->client_secret) && filled($this->username) && filled($this->password);
    }

    public function isAutomatic(): bool
    {
        return $this->mode === 'automatic';
    }
}
