<?php

namespace App\Repositories\Admin;

use App\Contracts\Repositories\AdminAuthRepositoryInterface;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AdminAuthRepository implements AdminAuthRepositoryInterface
{
    public function findByEmailForUpdate(string $email): ?User
    {
        return User::query()->where('email', $email)->lockForUpdate()->first();
    }

    public function dashboardStats(): array
    {
        $media = DB::table('entertainments')->where('status', 1)->whereNull('deleted_at');
        $now = now('UTC');
        $activeSubscriptions = DB::table('subscriptions')
            ->join('users', 'users.id', '=', 'subscriptions.user_id')
            ->where('subscriptions.status', 'active')
            ->whereNull('subscriptions.deleted_at')
            ->whereNull('users.deleted_at')
            ->where('users.status', 1)
            ->where('users.is_banned', false)
            ->where(function ($query) use ($now): void {
                $query->whereNull('subscriptions.end_date')->orWhere('subscriptions.end_date', '>', $now);
            });

        return [
            'viewers' => DB::table('users')->where('user_type', 'user')->whereNull('deleted_at')->count(),
            'subscribers' => (clone $activeSubscriptions)->where(function ($query): void {
                $query->where('subscriptions.is_trial', false)->orWhereNull('subscriptions.is_trial');
            })->distinct()->count('subscriptions.user_id'),
            'trialSubscribers' => (clone $activeSubscriptions)->where('subscriptions.is_trial', true)->distinct()->count('subscriptions.user_id'),
            'movies' => (clone $media)->where('type', 'movie')->count(),
            'series' => (clone $media)->whereIn('type', ['tvshow', 'tv_show'])->count(),
            'videos' => DB::table('videos')->where('status', 1)->whereNull('deleted_at')->count(),
            'liveChannels' => DB::table('live_tv_channel')->where('status', 1)->whereNull('deleted_at')->count(),
        ];
    }
}
