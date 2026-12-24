{{-- Every 5xx status without its own file (RM-02); 503 keeps the maintenance page (errors/503.blade.php). --}}
@include('errors.gfs-portal', ['gfsCode' => isset($exception) && $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
    ? (int) $exception->getStatusCode() : 500])
