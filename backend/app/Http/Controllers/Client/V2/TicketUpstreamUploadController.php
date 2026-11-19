<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Http\Controllers\Controller;
use App\Services\Ticket\TicketUpstreamAttachmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TicketUpstreamUploadController extends Controller
{
    public function upload(Request $request, TicketUpstreamAttachmentService $attachments): JsonResponse
    {
        return response()->json($attachments->upload($request->file('file')), 200);
    }
}
