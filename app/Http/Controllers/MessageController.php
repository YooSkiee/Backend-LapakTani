<?php

namespace App\Http\Controllers;

use App\Models\AppNotification;
use App\Models\Message;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class MessageController extends Controller
{
    // 1. Ambil daftar lawan bicara (Lobby Chat)
    public function contacts()
    {
        $myId = auth()->id();

        $messages = Message::with(['sender', 'receiver'])
            ->where(function ($q) use ($myId) {
                $q->where('sender_id', $myId)
                  ->orWhere('receiver_id', $myId);
            })
            ->orderBy('created_at', 'desc')
            ->get();

        $contacts = [];
        $seenUserIds = [];

        foreach ($messages as $msg) {
            $otherUser = ((int) $msg->sender_id === (int) $myId) ? $msg->receiver : $msg->sender;

            if (!$otherUser || (int) $otherUser->id === (int) $myId) {
                continue;
            }

            if (!in_array($otherUser->id, $seenUserIds)) {
                $seenUserIds[] = $otherUser->id;
                $contacts[] = [
                    'id'           => $otherUser->id,
                    'name'         => $otherUser->name,
                    'role'         => $otherUser->role,
                    'avatar'       => $otherUser->avatar ?? null,
                    'last_message' => $msg->message,
                    'last_time'    => $msg->created_at,
                ];
            }
        }

        return response()->json([
            'success' => true,
            'data'    => $contacts
        ]);
    }

    // 2. Ambil riwayat obrolan 2 arah dengan user tertentu
    public function getMessages($userId)
    {
        $myId = auth()->id();

        if ((int) $userId === (int) $myId) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak dapat membuka ruang chat dengan akun sendiri.'
            ], 422);
        }

        $partner = User::find($userId);

        if (!$partner) {
            return response()->json([
                'success' => false,
                'message' => 'Pengguna tidak ditemukan.'
            ], 404);
        }

        $messages = Message::where(function ($q) use ($myId, $userId) {
                $q->where('sender_id', $myId)->where('receiver_id', $userId);
            })
            ->orWhere(function ($q) use ($myId, $userId) {
                $q->where('sender_id', $userId)->where('receiver_id', $myId);
            })
            ->orderBy('created_at', 'asc')
            ->get();

        return response()->json([
            'success' => true,
            'partner' => [
                'id'     => $partner->id,
                'name'   => $partner->name,
                'role'   => $partner->role,
                'avatar' => $partner->avatar ?? null,
            ],
            'data' => $messages
        ]);
    }

    // 3. Kirim pesan baru + kirim notifikasi otomatis ke penerima
    public function sendMessage(Request $request)
    {
        $myId = auth()->id();

        $request->validate([
            'receiver_id' => 'required|exists:users,id',
            'message'     => 'required|string|max:2000',
        ]);

        if ((int) $request->receiver_id === (int) $myId) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak dapat mengirim pesan ke akun sendiri.'
            ], 422);
        }

        $msg = Message::create([
            'sender_id'   => $myId,
            'receiver_id' => $request->receiver_id,
            'message'     => $request->message,
        ]);

        // Kirim notifikasi ke lawan bicara
        $senderName = auth()->user()->name;
        AppNotification::send(
            $request->receiver_id,
            "💬 Pesan Baru dari {$senderName}",
            Str::limit($request->message, 80),
            'chat',
            "/chat/{$myId}"
        );

        return response()->json([
            'success' => true,
            'message' => 'Pesan terkirim',
            'data'    => $msg
        ], 201);
    }
}