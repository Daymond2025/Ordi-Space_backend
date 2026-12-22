<?php

namespace App\Models\Stock;

use App\Models\Categorie;
use App\Models\Commande;
use App\Models\Fournisseur;
use App\Models\Produit;
use App\Models\User;
use App\Services\Stock\StockConst;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/** Module Stock — voir la migration create_module_stock_tables. */
class StockProduit extends Model
{
    protected $table = 'stock_produits';

    protected $fillable = ['categorie_id','marque','modele','processeur','memoire_ram','stockage','ecran','etat','suivi_serie','garantie_mois','seuil_alerte','photo','produit_id','catalogues','quantite_catalogue_reprise','repris_le','cree_par'];

    protected function casts(): array
    {
        return ['suivi_serie' => 'boolean', 'catalogues' => 'array', 'garantie_mois' => 'integer', 'seuil_alerte' => 'integer', 'quantite_catalogue_reprise' => 'integer', 'repris_le' => 'datetime'];
    }

    protected $appends = ['nom', 'photo_url'];

    public function categorie(): BelongsTo
    {
        return $this->belongsTo(Categorie::class, 'categorie_id');
    }

    public function produit(): BelongsTo
    {
        return $this->belongsTo(Produit::class, 'produit_id')->withTrashed();
    }

    public function unites(): HasMany
    {
        return $this->hasMany(StockUnite::class, 'stock_produit_id');
    }

    /** « HP EliteBook 840 G6 – i5, 8 Go, 256 Go SSD » */
    public function getNomAttribute(): string
    {
        $carac = collect([$this->processeur, $this->memoire_ram, $this->stockage])->filter()->implode(', ');

        return trim($this->marque.' '.$this->modele).($carac ? ' – '.$carac : '');
    }

    public function getPhotoUrlAttribute(): ?string
    {
        return $this->photo ? Storage::disk('public')->url($this->photo) : null;
    }
}
