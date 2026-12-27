<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\RadioMaterialItem;
use App\Services\RadioMaterialOutreachService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RadioMaterialController extends Controller
{
    public function index(Request $request): View
    {
        $query = $this->filteredQuery($request);
        $items = $query->paginate(30)->withQueryString();

        $counts = [
            'total'         => RadioMaterialItem::count(),
            'mp3_available' => RadioMaterialItem::where('material_status', RadioMaterialItem::STATUS_MP3_AVAILABLE)->count(),
            'folder_pending'=> RadioMaterialItem::where('material_status', RadioMaterialItem::STATUS_FOLDER_PENDING)->count(),
            'listening'     => RadioMaterialItem::where('material_status', RadioMaterialItem::STATUS_LISTENING_LINK)->count(),
            'spam_trash'    => RadioMaterialItem::where('folder_scope', RadioMaterialItem::SCOPE_SPAM_TRASH)->count(),
        ];

        return view('admin.radio-materials.index', [
            'items'  => $items,
            'counts' => $counts,
            'filters'=> $request->only(['q', 'status', 'mailbox', 'scope', 'format']),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $rows = $this->filteredQuery($request)->get();

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'ID', 'Banda', 'Lanzamiento', 'Asunto', 'Remitente', 'Contacto Verificado',
                'Tecnico', 'Fecha', 'Buzones', 'Alcance', 'Estado Material', 'Formato',
                'Permiso Emision', 'Post ID', 'Seleccionado Radio', 'Aviso Seleccion', 'Solicitud Faltante',
            ]);
            foreach ($rows as $r) {
                fputcsv($out, [
                    $r->id,
                    $r->artist_name,
                    $r->release_title,
                    $r->subject,
                    $r->sender_email,
                    $r->verified_contact_email,
                    $r->is_technical_sender ? 'SI' : 'NO',
                    $r->received_at?->toIso8601String(),
                    implode(', ', $r->mailboxes ?? []),
                    $r->folder_scope,
                    $r->material_status,
                    $r->file_format,
                    $r->broadcast_permission,
                    $r->post_id,
                    $r->selected_for_radio ? 'SI' : 'NO',
                    $r->selection_notice_status,
                    $r->missing_request_status,
                ]);
            }
            fclose($out);
        }, 'material-para-radio-' . now()->format('Ymd-His') . '.csv');
    }

    public function select(Request $request, RadioMaterialItem $item): RedirectResponse
    {
        $item->selected_for_radio = $request->boolean('selected', true);
        if ($request->filled('radio_broadcast_at')) {
            $item->radio_broadcast_at = $request->date('radio_broadcast_at');
        }
        if ($request->filled('broadcast_permission')) {
            $item->broadcast_permission = (string) $request->string('broadcast_permission');
        }
        $item->save();

        return back()->with('status', "Registro #{$item->id} actualizado.");
    }

    public function sendSelectionNotice(RadioMaterialItem $item, RadioMaterialOutreachService $outreach): RedirectResponse
    {
        $res = $outreach->sendSelectionNotice($item);

        return back()->with($res['ok'] ? 'status' : 'error', $res['message'] ?? 'Aviso procesado.');
    }

    public function requestMissing(RadioMaterialItem $item, RadioMaterialOutreachService $outreach): RedirectResponse
    {
        $res = $outreach->sendMissingMaterialRequest($item);

        return back()->with($res['ok'] ? 'status' : 'error', $res['message'] ?? 'Solicitud procesada.');
    }

    protected function filteredQuery(Request $request)
    {
        $q = RadioMaterialItem::query()->with('post')->orderByDesc('received_at')->orderByDesc('id');

        if ($search = trim((string) $request->input('q', ''))) {
            $q->where(function ($sub) use ($search): void {
                $sub->where('artist_name', 'like', "%{$search}%")
                    ->orWhere('release_title', 'like', "%{$search}%")
                    ->orWhere('subject', 'like', "%{$search}%")
                    ->orWhere('sender_email', 'like', "%{$search}%")
                    ->orWhere('verified_contact_email', 'like', "%{$search}%");
            });
        }
        if ($status = trim((string) $request->input('status', ''))) {
            $q->where('material_status', $status);
        }
        if ($scope = trim((string) $request->input('scope', ''))) {
            $q->where('folder_scope', $scope);
        }
        if ($mailbox = trim((string) $request->input('mailbox', ''))) {
            $q->where('primary_mailbox', $mailbox);
        }
        if ($format = trim((string) $request->input('format', ''))) {
            $q->where('file_format', $format);
        }

        return $q;
    }
}