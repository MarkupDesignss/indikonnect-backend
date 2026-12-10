<?php
namespace App\Http\Controllers\API;
use App\Http\Controllers\Controller;
final class DigiLockerCallbackController extends Controller {
    public function show() {
        return response('<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>DigiLocker return</title><main><h1>Return to IndieKonnect registration</h1><p>Your browser has returned from DigiLocker. This does not mean verification succeeded. Go back to the original registration tab and choose Check verification status.</p></main></html>',200,['Content-Type'=>'text/html; charset=utf-8','Cache-Control'=>'no-store','Referrer-Policy'=>'no-referrer','Content-Security-Policy'=>"default-src 'none'; frame-ancestors 'none'",'X-Content-Type-Options'=>'nosniff']);
    }
}
