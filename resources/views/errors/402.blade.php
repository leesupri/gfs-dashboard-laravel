{{-- Laravel ships its own errors::402 view; this file makes the portal page win (RM-02). Other codes use 4xx/5xx. --}}
@include('errors.gfs-portal', ['gfsCode' => 402])
