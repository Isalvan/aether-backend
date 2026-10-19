<?php

namespace Flowt\Mail\Models;

use Illuminate\Database\Eloquent\Model;
use Platform\System\Traits\HasUuidV7;

/** @property string $transaction_id */
class MailMovement extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $table = 'flowt_mail_movements';

    protected $fillable = ['bank_email_id', 'movement_index', 'transaction_id'];
}
