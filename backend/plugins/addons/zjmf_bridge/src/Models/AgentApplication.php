<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Addons\ZjmfBridge\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
