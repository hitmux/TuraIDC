<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Addons\ZjmfBridge\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string|null $contact_name
 * @property string|null $contact_phone
 * @property string|null $contact_qq
 * @property string|null $company_name
 * @property string|null $reason
 * @property string $status
 * @property string|null $admin_note
 * @property string|null $api_key
 * @property string|null $api_key_ciphertext
 * @property string|null $api_key_hash
 * @property int|null $api_access_version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AgentApplication extends Model
{
    protected $fillable = [
        'user_id', 'contact_name', 'contact_phone', 'contact_qq', 'company_name',
        'reason', 'status', 'admin_note',
    ];

    protected $hidden = [
        'api_key',
        'api_key_ciphertext',
        'api_key_hash',
    ];

    protected function casts(): array
    {
        return ['api_key_ciphertext' => 'encrypted'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
