<?php

namespace App\Support;

use Closure;
use Illuminate\Http\Request;
use WeakMap;

/**
 * Valeurs de référence (tarifs, métiers…) lues une seule fois par requête HTTP : la base est distante, chaque
 * lecture évitée est un aller-retour réseau de moins. La mémoire suit l’objet requête et disparaît avec lui ; hors
 * requête HTTP (commandes planifiées), rien n’est gardé. Elle est vidée quand une de ces valeurs est modifiée.
 */
class RequestMemo
{
    /**
     * @var WeakMap<Request, array<string, mixed>>|null
     */
    private static ?WeakMap $memo = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $resolve
     * @return T
     */
    public static function remember(string $key, Closure $resolve): mixed
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return $resolve();
        }

        $request = request();
        self::$memo ??= new WeakMap;
        $values = self::$memo[$request] ?? [];

        if (! array_key_exists($key, $values)) {
            $values[$key] = $resolve();
            self::$memo[$request] = $values;
        }

        return $values[$key];
    }

    public static function flush(): void
    {
        self::$memo = null;
    }
}
