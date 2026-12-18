<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A paper kept for an employee: ID, offer letter, resignation… The file is on the private disk. */
class EmployeeDocument extends Model
{
    use Auditable, BelongsToTenant;

    public const TYPES = [
        'photo' => 'Photo', 'aadhaar' => 'Aadhaar card', 'pan' => 'PAN card', 'driving_licence' => 'Driving licence', 'id_proof' => 'Other ID proof',
        'address_proof' => 'Address proof', 'bank_proof' => 'Bank passbook or cheque', 'education' => 'Education certificate',
        'experience' => 'Experience letter', 'offer_letter' => 'Offer letter', 'contract' => 'Agreement', 'resignation' => 'Resignation letter',
        'relieving_letter' => 'Relieving letter', 'other' => 'Other',
    ];

    protected $fillable = ['user_id', 'type', 'title', 'expires_on', 'path', 'filename', 'mime', 'size', 'uploaded_by'];

    protected $hidden = ['path'];

    protected $appends = ['type_label'];

    protected function casts(): array
    {
        return ['expires_on' => 'date:Y-m-d', 'size' => 'integer'];
    }

    public function getTypeLabelAttribute(): string
    {
        return self::TYPES[$this->type] ?? 'Document';
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
