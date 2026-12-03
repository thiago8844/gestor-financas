<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentoAgente extends Model
{
    protected $table = 'agent_documents';
    protected $guarded = ['id'];
}
