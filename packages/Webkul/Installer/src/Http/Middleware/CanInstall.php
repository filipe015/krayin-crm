<?php

namespace Webkul\Installer\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Webkul\Installer\Helpers\DatabaseManager;

class CanInstall
{
    /**
     * Seconds an "install in progress" lock stays valid. The web installer seeds the users table (which makes the
     * database look installed) before the admin account is configured, so this lock keeps that one install run open;
     * an abandoned run stops counting after this long.
     */
    public const INSTALLING_LOCK_TTL = 3600;

    /**
     * Handles Requests if application is already installed then redirect to dashboard else to installer.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        if (Str::contains($request->getPathInfo(), '/install')) {
            // Blocked for every request once installed: X-Requested-With is client controlled, so AJAX is no exception.
            if ($this->isAlreadyInstalled()) {
                return redirect()->route('admin.dashboard.index');
            }
        } else {
            if (! $this->isAlreadyInstalled()) {
                return redirect()->route('installer.index');
            }
        }

        return $next($request);
    }

    /**
     * Check if application is already installed.
     */
    public function isAlreadyInstalled(): bool
    {
        if (file_exists(storage_path('installed'))) {
            return true;
        }

        if (static::installInProgress()) {
            return false;
        }

        if (app(DatabaseManager::class)->isInstalled()) {
            touch(storage_path('installed'));

            Event::dispatch('krayin.installed');

            return true;
        }

        return false;
    }

    /**
     * Path of the lock the web installer holds between running migrations and configuring the admin account.
     */
    public static function installingLockPath(): string
    {
        return storage_path('installing');
    }

    /**
     * Whether a web install run started by the installer itself (run-migration / run-seeder) is still open.
     */
    public static function installInProgress(): bool
    {
        $lock = static::installingLockPath();

        return file_exists($lock) && (time() - filemtime($lock)) < self::INSTALLING_LOCK_TTL;
    }
}
