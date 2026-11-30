<?php

namespace App\Http\Controllers;

use App\Support\ControllerMiddleware;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Routing\Controller as BaseController;

abstract class Controller extends BaseController
{
    use AuthorizesRequests, ValidatesRequests;

    /**
     * Middleware registered with $this->middleware() plus the ones a
     * controller declares in a static routeMiddleware() method.
     *
     * @return array<int, array{middleware: mixed, options: array}>
     */
    public function getMiddleware()
    {
        $declared = method_exists(static::class, 'routeMiddleware')
            ? static::routeMiddleware()
            : [];

        $extra = [];

        foreach ($declared as $item) {
            if (!$item instanceof ControllerMiddleware) {
                continue;
            }

            $options = array_filter([
                'only' => $item->only,
                'except' => $item->except,
            ], fn ($value) => $value !== null);

            foreach ((array) $item->middleware as $middleware) {
                $extra[] = ['middleware' => $middleware, 'options' => $options];
            }
        }

        return array_merge($this->middleware, $extra);
    }
}
