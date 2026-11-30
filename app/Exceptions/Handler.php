<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Request;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * Inputs never flashed to the session on validation errors.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            //
        });
    }

    /**
     * Mobile API (/api/*) always gets JSON errors, even without an
     * Accept: application/json header.
     */
    protected function shouldReturnJson($request, Throwable $e)
    {
        return ($request instanceof Request && $request->is('api/*'))
            || parent::shouldReturnJson($request, $e);
    }
}
