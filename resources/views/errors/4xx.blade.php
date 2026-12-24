{{-- Every 4xx status without its own file (RM-02): the code comes from the exception Laravel is rendering. --}}
@include('errors.gfs-portal', ['gfsCode' => isset($exception) && $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
    ? (int) $exception->getStatusCode() : 400])
