<?php
namespace App\Services;

use DateTimeZone;

/** Match Laravel's timezone validator, rather than relying on browser ICU's list. */
final class TimezoneCatalog
{
    public static function all(): array
    {
        $zones=[];
        foreach(DateTimeZone::listIdentifiers(DateTimeZone::ALL) as $id){
            $location=(new DateTimeZone($id))->getLocation();
            $country=$location['country_code']??null;
            $zones[]=['id'=>$id,'country'=>$country==='??'?null:$country];
        }
        return $zones;
    }
}
