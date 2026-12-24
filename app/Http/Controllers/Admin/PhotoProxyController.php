<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Services\UniMice\Endpoints\SuppliersEndpoint;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * Прокси фото платформы: <img> не умеет слать Authorization: Bearer,
 * а API отдаёт контент фото только с токеном. Браузер запрашивает
 * /admin/photos/{uuid} с сессией админки, мы дёргаем API сервисным
 * токеном и отдаём бинарник дальше.
 */
final class PhotoProxyController extends Controller
{
    public function __invoke(string $uuid): Response
    {
        if (preg_match('/^[A-Za-z0-9-]{10,64}$/', $uuid) !== 1) {
            abort(404);
        }

        $upstream = app(SuppliersEndpoint::class)->photoContent($uuid);

        if ($upstream->failed()) {
            abort($upstream->status() === 404 ? 404 : 502);
        }

        return response($upstream->body(), 200, [
            'Content-Type' => $upstream->header('Content-Type') ?? 'application/octet-stream',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
