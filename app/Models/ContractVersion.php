<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * DEC-024 — Version du contrat soumise a acceptation.
 *
 * Le hash est recalcule a chaque enregistrement du contenu : il sert de
 * preuve de ce qui a ete accepte. Une version deja publiee ne doit pas etre
 * modifiee (creer une nouvelle version a la place).
 */
class ContractVersion extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia, SoftDeletes;

    protected $fillable = [
        'audience', 'version', 'title', 'content',
        'document_path', 'content_hash', 'is_active', 'published_at',
    ];

    protected $casts = [
        'is_active'    => 'boolean',
        'published_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (ContractVersion $model) {
            // Le hash porte sur le texte seulement quand le contrat est un
            // texte. Pour un PDF, il est calcule a l'upload sur le fichier
            // lui-meme (voir ContractVersionController) et ne doit pas etre
            // ecrase ici.
            if ($model->isDirty('content') && empty($model->document_path)) {
                $model->content_hash = hash('sha256', (string) $model->content);
            }
        });
    }

    /** URL publique du PDF du contrat, si un fichier a ete televerse. */
    public function getDocumentUrlAttribute(): ?string
    {
        $media = $this->getFirstMedia('contract_document');

        return $media ? $media->getFullUrl() : null;
    }

    /** Desactive les autres versions du meme public. */
    public function activate(): void
    {
        self::where('audience', $this->audience)
            ->where('id', '!=', $this->id)
            ->update(['is_active' => false]);

        $this->is_active = true;
        if ($this->published_at === null) {
            $this->published_at = now();
        }
        $this->save();
    }

    public function acceptances()
    {
        return $this->hasMany(ContractAcceptance::class);
    }

    /** Version en vigueur pour un public donne. */
    public static function activeFor(string $audience): ?self
    {
        return self::where('audience', $audience)
            ->where('is_active', true)
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->first();
    }
}
