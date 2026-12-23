<?php
namespace App\Services;

/** Stateless, bounded diff of an already authorized JSON response. Never a data cache. */
final class IncrementalRead
{
    public const HEADER_LIMIT = 6000;
    public const VERSION = 1;
    public const PATHS = [
        'stats','contacts','people','permissions/people','logs','dashboard/analytics','dashboard/chat-users',
        'dashboard/chat-conversations','calls/history','workforce/state','workforce/attendance',
        'workforce/leave','workforce/live','workforce/notifications','workforce/balance',
    ];

    public static function supports(string $path): bool
    {
        return in_array($path,self::PATHS,true) || (bool)preg_match('~^chat/[1-9][0-9]*/history$~D',$path);
    }
    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
    private static function hash(mixed $value): string
    {
        return substr(hash('sha256', self::encode($value)), 0, 24);
    }
    private static function rowKey(mixed $row): ?string
    {
        if (!$row instanceof \stdClass) return null;
        $id = $row->id ?? $row->user_id ?? $row->peer_id ?? (($row->peer??null) instanceof \stdClass ? ($row->peer->id??null) : null);
        if ((!is_int($id) && !is_string($id)) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', (string)$id)) return null;
        return 'i'.(string)$id;
    }
    private static function safeKey(string $key): bool
    {
        return !in_array($key, ['__proto__','prototype','constructor'], true) && strlen($key)<=120;
    }
    private static function node(mixed $value, int $depth): object
    {
        $n = (object)['h'=>self::hash($value)];
        if ($depth < 0) return $n;
        if ($value instanceof \stdClass && $depth > 0 && count(get_object_vars($value)) <= 64) {
            $fields = new \stdClass;
            foreach (get_object_vars($value) as $key=>$child) {
                if (!self::safeKey((string)$key)) return $n;
                $fields->{(string)$key} = self::node($child, $depth-1);
            }
            $n->o = $fields;
        } elseif (is_array($value) && count($value) <= 100) {
            $rows = new \stdClass;
            foreach ($value as $row) {
                $key = self::rowKey($row);
                if ($key === null || property_exists($rows,$key)) return $n;
                $rows->$key = self::hash($row);
            }
            $n->r = $rows;
        }
        return $n;
    }
    private static function manifest(mixed $value): object
    {
        $limit=min(self::HEADER_LIMIT,max(300,(int)(strlen(self::encode($value))*0.8)));
        foreach ([3,2,1,-1] as $depth) {
            $m=(object)['v'=>self::VERSION,'root'=>self::node($value,$depth)];
            // Default JSON escapes non-ASCII, so the request header stays ASCII-safe.
            if (strlen(json_encode($m, JSON_THROW_ON_ERROR)) <= $limit) return $m;
        }
        throw new \RuntimeException('Unable to construct a bounded manifest.');
    }
    private static function validNode(mixed $n, int $depth=0): bool
    {
        if (!$n instanceof \stdClass || $depth>5 || !is_string($n->h??null) || !preg_match('/^[a-f0-9]{24}$/D',$n->h)) return false;
        if (isset($n->o,$n->r)) return false;
        if (isset($n->o)) {
            if (!$n->o instanceof \stdClass || count(get_object_vars($n->o))>64) return false;
            foreach (get_object_vars($n->o) as $key=>$child) if (!self::safeKey((string)$key)||!self::validNode($child,$depth+1)) return false;
        }
        if (isset($n->r)) {
            if (!$n->r instanceof \stdClass || count(get_object_vars($n->r))>100) return false;
            foreach (get_object_vars($n->r) as $key=>$h) if (!preg_match('/^i[A-Za-z0-9_-]{1,64}$/D',$key)||!is_string($h)||!preg_match('/^[a-f0-9]{24}$/D',$h)) return false;
        }
        return true;
    }
    private static function diff(mixed $value, object $current, object $known): ?array
    {
        if ($known->h === $current->h) return null;
        if (isset($known->o,$current->o) && $value instanceof \stdClass) {
            $set = new \stdClass; $remove=[];
            foreach (get_object_vars($current->o) as $key=>$child) {
                $key=(string)$key;
                $patch = property_exists($known->o,$key) ? self::diff($value->$key,$child,$known->o->$key) : ['value'=>$value->$key];
                if ($patch!==null) $set->$key=$patch;
            }
            foreach (get_object_vars($known->o) as $key=>$_) if (!property_exists($current->o,(string)$key)) $remove[]=(string)$key;
            // Preserve field ordering for chronological chart series as well as list ordering.
            $patch=['object'=>$set,'remove'=>$remove];
            if (array_keys(get_object_vars($known->o))!==array_keys(get_object_vars($current->o))) $patch['order']=array_map('strval',array_keys(get_object_vars($current->o)));
            return $patch;
        }
        if (isset($known->r,$current->r) && is_array($value)) {
            $upsert=[]; $order=[];
            foreach ($value as $row) {
                $key=self::rowKey($row); $order[]=$key;
                if (($known->r->$key??null)!==$current->r->$key) $upsert[]=[$key,$row];
            }
            return ['rows'=>$upsert,'order'=>$order];
        }
        return ['value'=>$value];
    }
    public static function response(mixed $data, string $header): array
    {
        $known=null;
        if ($header!=='1' && strlen($header)<=self::HEADER_LIMIT) {
            try { $known=json_decode($header,false,16,JSON_THROW_ON_ERROR); } catch (\JsonException) {}
        }
        $valid=$known instanceof \stdClass && ($known->v??null)===self::VERSION && self::validNode($known->root??null);
        if ($valid && $known->root->h===self::hash($data)) return ['mode'=>'same'];
        $manifest=self::manifest($data);
        if (!$valid) return ['mode'=>'full','manifest'=>$manifest,'data'=>$data];
        $patch=self::diff($data,$manifest->root,$known->root);
        return ['mode'=>'delta','manifest'=>$manifest,'patch'=>$patch];
    }
}
