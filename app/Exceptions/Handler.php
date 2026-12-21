<?php

namespace App\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * A list of the exception types that are not reported.
     *
     * @var string[]
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     *
     * @var string[]
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    protected function unauthenticated($request, AuthenticationException $exception)
    {
        if (!$request->isMethod('GET') || !$request->is('dashboard', 'dashboard/*')
            || $this->shouldReturnJson($request, $exception)) {
            return parent::unauthenticated($request, $exception);
        }

        // Laravel 8 saves the upstream request URL, which can omit both the
        // gateway prefix and the external port. Use the same public root as route().
        $query = $request->getQueryString();
        redirect()->setIntendedUrl(url()->current() . ($query === null ? '' : '?' . $query));

        return redirect()->route('login');
    }

    /**
     * Register the exception handling callbacks for the application.
     *
     * @return void
     */
    public function register()
    {
        $this->reportable(function (Throwable $e) {
            //
        });
    }
}
