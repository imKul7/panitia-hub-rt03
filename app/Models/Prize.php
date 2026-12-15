<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Prize extends Model {
    protected $table = 'prizes';
    protected $guarded = ['id'];

    public function distributions() { return $this->hasMany(PrizeDistribution::class); }
}
