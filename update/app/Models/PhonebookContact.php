<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class PhonebookContact extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'mobile',
        'phonebook',
        'customPhonebookName',
        // we’ll handle dynamic vars automatically later
    ];

    // Optional: allow dynamic var columns if they exist in DB
    public function getFillable()
    {
        $columns = Schema::getColumnListing($this->getTable());
        return array_merge(parent::getFillable(), $columns);
    }

    public function contact()
    {
        return $this->hasOne(Contact::class);
    }

}
