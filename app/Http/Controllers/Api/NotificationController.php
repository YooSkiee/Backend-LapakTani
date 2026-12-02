<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    // Ambil 25 notifikasi terbaru & jumlah yang belum dibaca
    public function index()
    {
        $userId = auth()->id();

        $notifications = AppNotification::where('user_id', $userId)
            ->orderBy('created_at', 'desc')
            ->limit(25)
            ->get();

        $unreadCount = AppNotification::where('user_id', $userId)
            ->where('is_read', false)
            ->count();

        return response()->json([
            'success'      => true,
            'unread_count' => $unreadCount,
            'data'         => $notifications,
        ]);
    }

    // Tandai 1 notifikasi sudah dibaca
    public function markAsRead($id)
    {
        $notif = AppNotification::where('user_id', auth()->id())->find($id);
        if ($notif) {
            $notif->update(['is_read' => true]);
        }

        return response()->json(['success' => true]);
    }

    // Tandai semua notifikasi sudah dibaca
    public function markAllAsRead()
    {
        AppNotification::where('user_id', auth()->id())
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return response()->json(['success' => true]);
    }
}