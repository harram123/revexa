<?php
namespace App\Services;
use Illuminate\Support\Facades\{DB,Schema};
final class SearchIndex {
    public static function available():bool {
        if(!config('crm.word_search')||DB::getDriverName()!=='mysql')return false;
        try{return (bool)cache()->remember('crm:word-index-available',60,fn()=>Schema::hasIndex('messages','crm_message_fulltext'));}catch(\Throwable $e){return false;}
    }
}
