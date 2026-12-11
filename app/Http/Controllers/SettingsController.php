<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use App\Models\Company;
use App\Models\Setting;
use App\Services\CurrencyService;
use App\Services\ShiftTimingService;

class SettingsController extends Controller
{
    public function index()
    {
        return Inertia::render('Settings/Index', [
            'mailSettings' => $this->getMailSettings(),
            'systemSettings' => $this->getSystemSettings(),
        ]);
    }

    public function mailSettings()
    {
        return Inertia::render('Settings/MailSettings', [
            'mailSettings' => $this->getMailSettings(),
        ]);
    }

    public function updateMailSettings(Request $request)
    {
        if (!auth()->user()->isAdmin()) {
            abort(403, 'Unauthorized. Only Super Admin can modify mail settings.');
        }

        $request->validate([
            'mail_mailer' => 'required|in:smtp,mailgun,ses,postmark,resend,sendmail,log,array',
            'mail_host' => 'required_if:mail_mailer,smtp',
            'mail_port' => 'required_if:mail_mailer,smtp|integer|min:1|max:65535',
            'mail_username' => 'required_if:mail_mailer,smtp',
            'mail_password' => 'required_if:mail_mailer,smtp',
            'mail_encryption' => 'required_if:mail_mailer,smtp|in:tls,ssl',
            'mail_from_address' => 'required|email',
            'mail_from_name' => 'required|string|max:255',
            'email_notifications_enabled' => 'nullable|boolean',
        ]);

        // Save email notification toggle to DB settings
        if ($request->has('email_notifications_enabled')) {
            Setting::set('email_notifications_enabled', $request->boolean('email_notifications_enabled') ? '1' : '0');
        }

        try {
            $envData = [
                'MAIL_MAILER'       => $request->mail_mailer,
                'MAIL_HOST'         => $request->mail_host ?? '',
                'MAIL_PORT'         => $request->mail_port ?? '',
                'MAIL_USERNAME'     => $request->mail_username ?? '',
                'MAIL_ENCRYPTION'   => $request->mail_encryption ?? 'tls',
                'MAIL_FROM_ADDRESS' => $request->mail_from_address,
                'MAIL_FROM_NAME'    => $request->mail_from_name,
            ];

            // SECURITY FIX #6: Only write password to .env if user actually changed it
            // (not the masked '***' placeholder returned by getMailSettings).
            if ($request->mail_password && $request->mail_password !== '***') {
                $envData['MAIL_PASSWORD'] = $request->mail_password;
            }

            $this->updateEnvironmentFile($envData);

            // Re-configure mail at runtime so the updated values take effect
            // immediately in this process without requiring a server restart.
            $password = $request->mail_password && $request->mail_password !== '***'
                ? $request->mail_password
                : config('mail.mailers.smtp.password', '');

            config([
                'mail.default'                           => $request->mail_mailer,
                'mail.mailers.smtp.host'                 => $request->mail_host ?? '127.0.0.1',
                'mail.mailers.smtp.port'                 => $request->mail_port ?? 587,
                'mail.mailers.smtp.username'             => $request->mail_username ?? '',
                'mail.mailers.smtp.password'             => $password,
                'mail.mailers.smtp.encryption'           => $request->mail_encryption ?? 'tls',
                'mail.from.address'                      => $request->mail_from_address,
                'mail.from.name'                         => $request->mail_from_name,
            ]);

            // Clear config cache so next request reads fresh .env values.
            try {
                \Illuminate\Support\Facades\Artisan::call('config:clear');
            } catch (\Exception $artisanEx) {
                // Non-fatal: cache clear failure should not block save success.
                \Illuminate\Support\Facades\Log::warning('Mail settings: config:clear failed: ' . $artisanEx->getMessage());
            }

            return back()->with('success', 'Mail settings updated successfully!');
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to update mail settings: ' . $e->getMessage());
        }
    }

    public function testMailSettings(Request $request)
    {
        if (!auth()->user()->isAdmin()) {
            abort(403, 'Unauthorized.');
        }

        $request->validate([
            'test_email' => 'required|email',
        ]);

        try {
            // If the caller passes current mail settings in the request body
            // (from the live form), apply them at runtime before sending.
            if ($request->has('mail_mailer')) {
                $password = ($request->mail_password && $request->mail_password !== '***')
                    ? $request->mail_password
                    : config('mail.mailers.smtp.password');

                config([
                    'mail.default'                 => $request->mail_mailer,
                    'mail.mailers.smtp.host'       => $request->mail_host ?? config('mail.mailers.smtp.host'),
                    'mail.mailers.smtp.port'       => $request->mail_port ?? config('mail.mailers.smtp.port'),
                    'mail.mailers.smtp.username'   => $request->mail_username ?? config('mail.mailers.smtp.username'),
                    'mail.mailers.smtp.password'   => $password,
                    'mail.mailers.smtp.encryption' => $request->mail_encryption ?? config('mail.mailers.smtp.encryption'),
                    'mail.from.address'            => $request->mail_from_address ?? config('mail.from.address'),
                    'mail.from.name'               => $request->mail_from_name ?? config('mail.from.name'),
                ]);

                // Swap the mailer singleton so it uses the updated config
                app()->forgetInstance('mailer');
                app()->forgetInstance('swift.mailer');
                app()->forgetInstance('swift.transport');
            }

            // Send test email
            Mail::raw('This is a test email from your application.', function ($message) use ($request) {
                $message->to($request->test_email)
                    ->subject('Test Email from ' . config('app.name'));
            });

            return response()->json([
                'success' => true,
                'message' => 'Test email sent successfully!'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to send test email: ' . $e->getMessage()
            ], 500);
        }
    }

    public function systemSettings()
    {
        return Inertia::render('Settings/SystemSettings', [
            'systemSettings' => $this->getSystemSettings(),
        ]);
    }

    private function authorizeSettingsWrite(): void
    {
        $user = auth()->user();
        if (!$user || (!$user->isAdmin() && !$user->isHR() && !$user->hasPermission('manage-settings'))) {
            abort(403, 'Unauthorized. Only administrators or HR can modify settings.');
        }
    }

    private function resolveSettingsCompanyId(?Request $request = null, bool $forWrite = false): ?int
    {
        $user = auth()->user();
        if (!$user) {
            abort(403, 'Unauthenticated.');
        }

        if ($user->isAdmin()) {
            if ($request && $request->filled('company_id')) {
                return (int) $request->input('company_id');
            }
            return null;
        }

        $assignedIds = $user->getAssignedCompanyIds();
        if ($request && $request->filled('company_id')) {
            $requestedId = (int) $request->input('company_id');
            if (!$assignedIds->contains($requestedId)) {
                abort(403, 'Unauthorized access to another branch settings.');
            }
            return $requestedId;
        }

        $fallbackId = $assignedIds->first();
        if (!$fallbackId) {
            if ($forWrite) {
                abort(403, 'Unauthorized. Non-admin users cannot modify global settings.');
            }
            return null;
        }

        return (int) $fallbackId;
    }

    public function updateSystemSettings(Request $request)
    {
        $this->authorizeSettingsWrite();
        $user = auth()->user();
        $companyId = $this->resolveSettingsCompanyId($request, true);

        // Only Super Admin can save to .env
        $saveToEnv = $request->input('save_to_env');
        if ($saveToEnv && !$user->isAdmin()) {
            abort(403, 'Unauthorized. Only Super Admin can save settings to the environment file.');
        }

        $allowedTemplates = ['relieving_letter', 'relieving_letter_classic', 'relieving_letter_modern', 'relieving_letter_comprehensive'];

        $request->validate([
            'app_name' => 'required|string|max:255',
            'app_url' => 'required|url',
            'app_timezone' => 'required|string',
            'app_locale' => 'required|string|max:10',
            'app_country' => 'nullable|string|in:QA,IN,AE,SA,US,GB,UK,ALL',
            'currency' => 'required|string|max:10',
            'currency_symbol' => 'required|string|max:10',
            'logo' => 'nullable|image|mimes:png,jpg,jpeg,webp|max:2048',
            'favicon' => 'nullable|mimes:ico,png|max:512',
            'company_stamp' => 'nullable|image|mimes:png,jpg,jpeg,webp|max:2048',
            'theme_color' => ['nullable', 'string', 'regex:/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/'],
            'secondary_color' => ['nullable', 'string', 'regex:/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/'],
            'accent_color' => ['nullable', 'string', 'regex:/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/'],
            'app_font' => 'nullable|string|in:Inter,Roboto,Poppins,Nunito,Outfit',
            'relieving_letter_template' => ['nullable', 'string', \Illuminate\Validation\Rule::in($allowedTemplates)],
            'offboarding_send_email' => 'nullable|boolean',
            'offboarding_send_sms' => 'nullable|boolean',
            'pin_failed_send_email' => 'nullable|boolean',
            'pin_failed_send_sms' => 'nullable|boolean',
        ]);

        try {
            // Handle logo upload
            if ($request->hasFile('logo')) {
                // Delete old logo if exists
                $oldLogo = Setting::get('app_logo', null, $companyId);
                if ($oldLogo && Storage::disk('public')->exists($oldLogo)) {
                    Storage::disk('public')->delete($oldLogo);
                }

                // Store new logo
                $logoPath = $request->file('logo')->store('branding', 'public');
                Setting::set('app_logo', $logoPath, 'branding', 'string', $companyId);
            }

            // Handle favicon upload
            if ($request->hasFile('favicon')) {
                // Delete old favicon if exists
                $oldFavicon = Setting::get('favicon', null, $companyId);
                if ($oldFavicon && Storage::disk('public')->exists($oldFavicon)) {
                    Storage::disk('public')->delete($oldFavicon);
                }

                // Store new favicon
                $faviconPath = $request->file('favicon')->store('branding', 'public');
                Setting::set('favicon', $faviconPath, 'branding', 'string', $companyId);
            }

            // Handle company stamp upload
            if ($request->hasFile('company_stamp')) {
                // Delete old stamp if exists
                $oldStamp = Setting::get('company_stamp', null, $companyId);
                if ($oldStamp && Storage::disk('public')->exists($oldStamp)) {
                    Storage::disk('public')->delete($oldStamp);
                }

                // Store new stamp
                $stampPath = $request->file('company_stamp')->store('branding', 'public');
                Setting::set('company_stamp', $stampPath, 'branding', 'string', $companyId);
            }

            // SECURITY: Sanitize user input against Stored XSS before saving to settings/env
            $appName = strip_tags($request->app_name);
            $appUrl = filter_var($request->app_url, FILTER_SANITIZE_URL);
            $currency = strip_tags($request->currency);
            $currencySymbol = strip_tags($request->currency_symbol);
            $appFont = preg_replace('/[^a-zA-Z0-9_\-]/', '', $request->app_font ?: 'Inter');

            // Store branding settings in Setting model
            Setting::set('app_name', $appName, 'branding', 'string', $companyId);
            Setting::set('app_url', $appUrl, 'branding', 'string', $companyId);
            Setting::set('app_timezone', $request->app_timezone, 'branding', 'string', $companyId);
            Setting::set('app_locale', $request->app_locale, 'branding', 'string', $companyId);
            Setting::set('app_country', $request->app_country ?: CurrencyService::countryForCode($currency), 'branding', 'string', $companyId);
            Setting::set('currency', $currency, 'branding', 'string', $companyId);
            Setting::set('currency_symbol', $currencySymbol, 'branding', 'string', $companyId);
            Setting::set('theme_color', $request->theme_color ?: '#090b4e', 'branding', 'string', $companyId);
            Setting::set('secondary_color', $request->secondary_color ?: '#103c7f', 'branding', 'string', $companyId);
            Setting::set('accent_color', $request->accent_color ?: '#818cf8', 'branding', 'string', $companyId);
            Setting::set('app_font', $appFont, 'branding', 'string', $companyId);

            // Notification Sound Settings
            if ($request->has('notification_sound_enabled')) {
                $soundEnabled = ($request->notification_sound_enabled === 'true' || $request->notification_sound_enabled === true || $request->notification_sound_enabled === '1' || $request->notification_sound_enabled === 1) ? '1' : '0';
                Setting::set('notification_sound_enabled', $soundEnabled, 'notification', 'string', $companyId);
            }
            if ($request->filled('notification_sound_file')) {
                $approvedSounds = ['/sounds/notification.mp3', '/sounds/notification-chime.mp3'];
                $selectedSound = in_array($request->notification_sound_file, $approvedSounds) ? $request->notification_sound_file : '/sounds/notification.mp3';
                Setting::set('notification_sound_file', $selectedSound, 'notification', 'string', $companyId);
            }

            // Offboarding / Relieving Letter settings
            if ($request->filled('relieving_letter_template')) {
                $allowed = ['relieving_letter', 'relieving_letter_classic', 'relieving_letter_modern', 'relieving_letter_comprehensive'];
                $tpl = in_array($request->relieving_letter_template, $allowed) ? $request->relieving_letter_template : 'relieving_letter';
                Setting::set('relieving_letter_template', $tpl, 'offboarding', 'string', $companyId);
            }
            if ($request->has('offboarding_send_email')) {
                Setting::set('offboarding_send_email', $request->boolean('offboarding_send_email') ? '1' : '0', 'offboarding', 'string', $companyId);
            }
            if ($request->has('offboarding_send_sms')) {
                Setting::set('offboarding_send_sms', $request->boolean('offboarding_send_sms') ? '1' : '0', 'offboarding', 'string', $companyId);
            }
            if ($request->has('pin_failed_send_email')) {
                Setting::set('pin_failed_send_email', $request->boolean('pin_failed_send_email') ? '1' : '0', 'security', 'string', $companyId);
            }
            if ($request->has('pin_failed_send_sms')) {
                Setting::set('pin_failed_send_sms', $request->boolean('pin_failed_send_sms') ? '1' : '0', 'security', 'string', $companyId);
            }

            if ($saveToEnv === true || $saveToEnv === 'true' || $saveToEnv === '1' || $saveToEnv === 1) {
                $this->updateEnvironmentFile([
                    'APP_NAME' => $appName,
                    'APP_URL' => $appUrl,
                    'APP_TIMEZONE' => $request->app_timezone,
                    'APP_LOCALE' => $request->app_locale,
                ]);
            }

            return back()->with('success', 'System settings updated successfully!');
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to update system settings: ' . $e->getMessage());
        }
    }

    public function deleteSystemLogo()
    {
        try {
            $logo = Setting::get('app_logo');
            if ($logo && Storage::disk('public')->exists($logo)) {
                Storage::disk('public')->delete($logo);
            }
            Setting::set('app_logo', null, 'branding', 'string');

            return back()->with('success', 'Logo deleted successfully!');
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to delete logo: ' . $e->getMessage());
        }
    }

    public function deleteSystemFavicon()
    {
        try {
            $favicon = Setting::get('favicon');
            if ($favicon && Storage::disk('public')->exists($favicon)) {
                Storage::disk('public')->delete($favicon);
            }
            Setting::set('favicon', null, 'branding', 'string');

            return back()->with('success', 'Favicon deleted successfully!');
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to delete favicon: ' . $e->getMessage());
        }
    }

    public function deleteSystemStamp()
    {
        try {
            $stamp = Setting::get('company_stamp');
            if ($stamp && Storage::disk('public')->exists($stamp)) {
                Storage::disk('public')->delete($stamp);
            }
            Setting::set('company_stamp', null, 'branding', 'string');

            return back()->with('success', 'Company stamp deleted successfully!');
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to delete company stamp: ' . $e->getMessage());
        }
    }

    private function getMailSettings()
    {
        // Read directly from the .env file instead of the PHP process-level env cache
        // so that values saved via updateMailSettings() are reflected immediately
        // after the config:clear call, even before the next full server restart.
        $envPath = base_path('.env');
        $envValues = [];
        if (file_exists($envPath)) {
            foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $envValues[trim($k)] = trim($v, " \t\n\r\0\x0B\"'");
            }
        }

        $get = fn (string $key, mixed $default = '') => $envValues[$key] ?? $default;

        return [
            'mail_mailer'       => $get('MAIL_MAILER', 'log'),
            'mail_host'         => $get('MAIL_HOST', '127.0.0.1'),
            'mail_port'         => $get('MAIL_PORT', 2525),
            'mail_username'     => $get('MAIL_USERNAME', ''),
            // SECURITY FIX #6: Never expose raw SMTP password to the frontend.
            // The actual password is masked; saving an unchanged '***' value is
            // handled by the update method which ignores masked values.
            'mail_password'     => ($get('MAIL_PASSWORD', '') !== '' && $get('MAIL_PASSWORD', '') !== 'null') ? '***' : '',
            'mail_encryption'   => $get('MAIL_ENCRYPTION', 'tls'),
            'mail_from_address' => $get('MAIL_FROM_ADDRESS', 'hello@example.com'),
            'mail_from_name'    => $get('MAIL_FROM_NAME', 'Example'),
            'has_session_settings' => false,
            'available_mailers' => [
                'smtp'     => 'SMTP',
                'mailgun'  => 'Mailgun',
                'ses'      => 'Amazon SES',
                'postmark' => 'Postmark',
                'resend'   => 'Resend',
                'sendmail' => 'Sendmail',
                'log'      => 'Log (for testing)',
                'array'    => 'Array (for testing)',
            ],
            // Email notification toggles (per-company stored in settings table)
            'email_notifications_enabled' => Setting::get('email_notifications_enabled', '1') === '1',
        ];
    }

    public function clearSessionSettings()
    {
        session()->forget('temp_mail_settings');
        session()->forget('temp_system_settings');
        return back()->with('success', 'Session settings cleared successfully!');
    }

    private function getSystemSettings()
    {
        $companyId = $this->resolveSettingsCompanyId(request(), false);

        return [
            'app_name' => Setting::get('app_name', config('app.name', 'Laravel'), $companyId),
            'app_url' => Setting::get('app_url', config('app.url', 'http://localhost'), $companyId),
            'app_timezone' => Setting::get('app_timezone', config('app.timezone', 'UTC'), $companyId),
            'app_locale' => Setting::get('app_locale', config('app.locale', 'en'), $companyId),
            'app_country' => Setting::get('app_country', CurrencyService::defaultCountry($companyId), $companyId),
            'currency' => CurrencyService::code($companyId),
            'currency_symbol' => CurrencyService::symbol($companyId),
            'app_logo' => Setting::get('app_logo', null, $companyId),
            'favicon' => Setting::get('favicon', null, $companyId),
            'company_stamp' => Setting::get('company_stamp', null, $companyId),
            'theme_color' => Setting::get('theme_color', '#090b4e', $companyId),
            'secondary_color' => Setting::get('secondary_color', '#103c7f', $companyId),
            'accent_color' => Setting::get('accent_color', '#818cf8', $companyId),
            'app_font' => Setting::get('app_font', 'Inter', $companyId),
            'notification_sound_enabled' => Setting::get('notification_sound_enabled', '1', $companyId) === '1',
            'notification_sound_file' => Setting::get('notification_sound_file', '/sounds/notification.mp3', $companyId),
            'available_sounds' => [
                ['label' => 'Subtle Ding (Default)', 'value' => '/sounds/notification.mp3'],
                ['label' => 'Melodic Chime', 'value' => '/sounds/notification-chime.mp3'],
            ],
            // Offboarding / Relieving Letter settings
            'relieving_letter_template' => Setting::get('relieving_letter_template', 'relieving_letter', $companyId),
            'offboarding_send_email' => Setting::get('offboarding_send_email', '1', $companyId) === '1',
            'offboarding_send_sms' => Setting::get('offboarding_send_sms', '0', $companyId) === '1',
            'pin_failed_send_email' => Setting::get('pin_failed_send_email', '1', $companyId) === '1',
            'pin_failed_send_sms' => Setting::get('pin_failed_send_sms', '0', $companyId) === '1',
            'available_relieving_templates' => [
                ['value' => 'relieving_letter',              'label' => 'Standard (Original)',        'description' => 'Simple clean A4 experience & relieving certificate'],
                ['value' => 'relieving_letter_classic',      'label' => 'Classic (Formal / Legal)',   'description' => 'Double border, embossed official seal — ideal for conservative organisations'],
                ['value' => 'relieving_letter_modern',       'label' => 'Modern (Executive)',         'description' => 'Branded header bar, grid-style data, verification code footer'],
                ['value' => 'relieving_letter_comprehensive','label' => 'Comprehensive (Full Audit)', 'description' => 'Multi-section clearance table, signature + seal columns'],
            ],
            'app_debug' => config('app.debug', false),
            'has_session_settings' => false,
            'available_timezones' => $this->getAvailableTimezones(),
            'available_locales' => [
                'en' => 'English',
                'es' => 'Spanish',
                'fr' => 'French',
                'de' => 'German',
                'ar' => 'Arabic',
            ],
        ];
    }

    private function getAvailableTimezones()
    {
        $timezones = [];
        $identifiers = timezone_identifiers_list();

        foreach ($identifiers as $identifier) {
            $timezones[$identifier] = $identifier . ' (' . $this->getTimezoneOffset($identifier) . ')';
        }

        return $timezones;
    }

    private function getTimezoneOffset($timezone)
    {
        $dateTimeZone = new \DateTimeZone($timezone);
        $dateTime = new \DateTime('now', $dateTimeZone);
        return $dateTime->format('P');
    }

    private function updateEnvironmentFile($data)
    {
        $path = base_path('.env');

        if (!File::exists($path)) {
            throw new \Exception('.env file not found');
        }

        $content = File::get($path);

        foreach ($data as $key => $value) {
            // SECURITY FIX #7: Sanitize both key and value before using in regex.
            // preg_quote prevents regex injection via crafted key names.
            // Only allow alphanumeric + underscore keys (standard .env format).
            if (!preg_match('/^[A-Z0-9_]+$/', $key)) {
                \Illuminate\Support\Facades\Log::warning('updateEnvironmentFile: Skipping invalid env key: ' . $key);
                continue;
            }

            // SECURITY FIX: Strip newlines (\r, \n) and escape double quotes to prevent .env injection breakout
            $cleanValue = str_replace(["\r", "\n"], '', (string) $value);
            $safeValue = str_replace('"', '\\"', $cleanValue);
            $quotedKey = preg_quote($key, '/');

            if (preg_match("/^{$quotedKey}=/m", $content)) {
                // Update existing key
                $content = preg_replace("/^{$quotedKey}=.*/m", "{$key}=\"{$safeValue}\"", $content);
            } else {
                // Add new key at the end
                $content .= "\n{$key}=\"{$safeValue}\"";
            }
        }

        File::put($path, $content);
    }

    // ==================== Attendance Settings ====================

    public function attendanceSettings(Request $request)
    {
        $user = auth()->user();
        $assignedCompanyIds = $user->isAdmin() ? collect() : $user->getAssignedCompanyIds();

        $companies = $user->isAdmin()
            ? Company::withoutGlobalScope('company')->orderBy('name')->get(['id', 'name'])
            : ($assignedCompanyIds->isNotEmpty()
                ? Company::withoutGlobalScope('company')->whereIn('id', $assignedCompanyIds)->orderBy('name')->get(['id', 'name'])
                : collect());

        if ($user->isAdmin()) {
            $companyId = $request->filled('company_id') ? (int) $request->query('company_id') : null;
        } else {
            $fallbackId = $user->employee?->company_id ?: $user->company_id ?: $assignedCompanyIds->first();
            $requestedId = $request->filled('company_id') ? (int) $request->query('company_id') : null;
            if ($requestedId && ($assignedCompanyIds->contains($requestedId) || $requestedId === (int) $fallbackId)) {
                $companyId = $requestedId;
            } else {
                $companyId = $fallbackId ? (int) $fallbackId : null;
            }
        }

        $settings = $this->getModuleSettings('attendance', $companyId);
        $globalShiftDefaults = ShiftTimingService::getGlobalShiftSettings();

        foreach ($globalShiftDefaults as $k => $v) {
            if (!isset($settings[$k]) || $settings[$k] === '' || $settings[$k] === null) {
                $settings[$k] = $v;
            }
        }

        return Inertia::render('Settings/AttendanceSettings', [
            'settings'            => $settings,
            'companies'           => $companies,
            'selectedCompanyId'   => $companyId,
            'canManageGlobal'     => $user->isAdmin(),
            'hasCustomShifts'     => ShiftTimingService::branchHasCustomShifts($companyId),
            'globalShiftDefaults' => $globalShiftDefaults,
        ]);
    }

    public function updateAttendanceSettings(Request $request)
    {
        // SECURITY FIX #14: Only admin or HR can modify company-wide attendance settings.
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR()) {
            abort(403, 'Unauthorized. Only Admin or HR can modify attendance settings.');
        }

        $validated = $request->validate(array_merge([
            'company_id'                    => 'nullable|exists:companies,id',
            'use_custom_shifts'             => 'nullable|boolean',
            'reset_branch_shifts'           => 'nullable|boolean',
            'clock_in_grace_period'         => 'nullable|integer|min:0',
            'late_arrival_threshold'        => 'nullable|integer|min:0',
            'early_departure_threshold'     => 'nullable|integer|min:0',
            'auto_clock_out_time'           => 'nullable|date_format:H:i',
            'max_break_duration'            => 'nullable|integer|min:0',
            'overtime_calculation_method'   => 'nullable|in:hourly,daily,weekly',
            'overtime_approval_required'    => 'nullable|boolean',
            'weekend_days'                  => 'nullable|array',
            'weekend_days.*'                => 'string|in:Sunday,Monday,Tuesday,Wednesday,Thursday,Friday,Saturday',
            'company_opening_time'          => 'nullable|string',
            'company_closing_time'          => 'nullable|string',
            'standard_working_hours'        => 'nullable|numeric|min:1|max:24',
        ], ShiftTimingService::validationRules()));

        if ($user->isAdmin()) {
            $companyId = $request->filled('company_id') ? (int) $validated['company_id'] : null;
        } else {
            $assignedCompanyIds = $user->getAssignedCompanyIds();
            $fallbackId = $user->employee?->company_id ?: $user->company_id ?: $assignedCompanyIds->first();

            if ($request->filled('company_id')) {
                $requestedId = (int) $validated['company_id'];
                if (!$assignedCompanyIds->contains($requestedId) && $requestedId !== (int) $fallbackId) {
                    abort(403, 'Unauthorized access to another branch.');
                }
                $companyId = $requestedId;
            } else {
                if (!$fallbackId) {
                    abort(403, 'Unauthorized: Non-admin users cannot modify global attendance settings.');
                }
                $companyId = (int) $fallbackId;
            }
        }

        if ($companyId !== null && $request->boolean('reset_branch_shifts')) {
            ShiftTimingService::clearBranchShiftTimings($companyId);
            return back()->with('success', 'Branch shift timings reset to Global Attendance Settings.');
        }

        $shiftKeys = ShiftTimingService::settingKeys();
        $shiftPayload = array_intersect_key($validated, array_flip($shiftKeys));

        foreach ($validated as $key => $value) {
            if (in_array($key, ['company_id', 'use_custom_shifts', 'reset_branch_shifts'], true) || in_array($key, $shiftKeys, true)) {
                continue;
            }
            if ($key === 'weekend_days') {
                $value = array_values(array_unique(is_array($value) ? $value : []));
                Setting::set($key, $value, 'attendance', 'json', $companyId);
                continue;
            }
            Setting::set($key, $value, 'attendance', $this->getSettingType($value), $companyId);
        }

        $useCustom = $companyId === null
            ? true
            : ($request->has('use_custom_shifts') ? $request->boolean('use_custom_shifts') : !empty($shiftPayload));

        if ($companyId === null || $request->has('use_custom_shifts') || !empty($shiftPayload)) {
            ShiftTimingService::saveShiftTimings($companyId, $useCustom, $shiftPayload);
        }

        return back()->with('success', 'Attendance settings updated successfully!');
    }

    // ==================== Leave Settings ====================

    public function leaveSettings(Request $request)
    {
        $user = auth()->user();
        $companyId = $user->isAdmin()
            ? ($request->filled('company_id') ? (int) $request->query('company_id') : null)
            : $this->resolveSettingsCompanyId($request, false);

        $settings = $this->getModuleSettings('leave', $companyId);
        $defaults = [
            'leave_accrual_method'            => 'monthly',
            'carry_forward_enabled'           => true,
            'max_carry_forward_days'          => 10,
            'leave_approval_workflow'         => 'multi',
            'leave_l1_approver_roles'         => ['manager'],
            'leave_l2_approver_roles'         => ['hr', 'admin'],
            'leave_require_manager_before_hr' => true,
            'leave_allow_admin_override'      => true,
            'leave_no_manager_fallback'       => 'hr',
            'minimum_notice_period'           => 3,
            'max_consecutive_days'            => 15,
            'negative_balance_allowed'        => false,
            'probation_leave_eligibility'     => false,
            'enable_leave_attachment'         => false,
            'attachment_max_size_mb'          => 5,
            'attachment_allowed_types'        => 'pdf,jpg,jpeg,png,doc,docx',
        ];
        $settings = array_merge($defaults, $settings);

        $companies = $user->isAdmin()
            ? Company::orderBy('name')->get(['id', 'name'])
            : Company::whereIn('id', $user->getAssignedCompanyIds())->orderBy('name')->get(['id', 'name']);

        $availableRoles = \App\Models\Role::where('is_active', true)
            ->where('slug', '!=', 'employee')
            ->orderBy('name')
            ->get(['id', 'name', 'slug']);

        return Inertia::render('Settings/LeaveSettings', [
            'settings'            => $settings,
            'companies'           => $companies,
            'availableRoles'      => $availableRoles,
            'selected_company_id' => $companyId ? (int) $companyId : null,
            'is_admin'            => $user->isAdmin(),
        ]);
    }

    public function updateLeaveSettings(Request $request)
    {
        $this->authorizeSettingsWrite();
        $validated = $request->validate([
            'scope_type'                      => 'nullable|in:global,company',
            'company_id'                      => 'nullable|exists:companies,id',
            'leave_accrual_method'            => 'nullable|in:monthly,yearly,custom',
            'carry_forward_enabled'           => 'nullable|boolean',
            'max_carry_forward_days'          => 'nullable|integer|min:0',
            'leave_approval_workflow'         => 'nullable|in:single,multi',
            'leave_l1_approver_roles'         => 'nullable|array',
            'leave_l1_approver_roles.*'       => 'string|exists:roles,slug',
            'leave_l2_approver_roles'         => 'nullable|array',
            'leave_l2_approver_roles.*'       => 'string|exists:roles,slug',
            'leave_require_manager_before_hr' => 'nullable|boolean',
            'leave_allow_admin_override'      => 'nullable|boolean',
            'leave_no_manager_fallback'       => 'nullable|in:branch_l1,hr',
            'minimum_notice_period'           => 'nullable|integer|min:0',
            'max_consecutive_days'            => 'nullable|integer|min:0',
            'negative_balance_allowed'        => 'nullable|boolean',
            'probation_leave_eligibility'     => 'nullable|boolean',
            'enable_leave_attachment'         => 'nullable|boolean',
            'attachment_max_size_mb'          => 'nullable|integer|min:1|max:100',
            'attachment_allowed_types'        => 'nullable|string|max:500',
        ]);

        $user = auth()->user();
        $scopeType = $request->input('scope_type', $user->isAdmin() ? 'global' : 'company');
        if (!$user->isAdmin() && $scopeType === 'global') {
            abort(403, 'Unauthorized. Non-admin users cannot modify global leave settings.');
        }

        $companyId = ($scopeType === 'company')
            ? $this->resolveSettingsCompanyId($request, true)
            : null;
        if (!$user->isAdmin() && !$companyId) {
            abort(403, 'Unauthorized. Branch context is required.');
        }

        unset($validated['scope_type'], $validated['company_id']);

        foreach ($validated as $key => $value) {
            Setting::set($key, $value, 'leave', $this->getSettingType($value), $companyId);
        }

        return back()->with('success', 'Leave settings updated successfully!');
    }

    // ==================== Payroll Settings ====================

    public function payrollSettings(Request $request)
    {
        $user = auth()->user();
        $companyId = $user->isAdmin()
            ? ($request->filled('company_id') ? (int) $request->query('company_id') : null)
            : $this->resolveSettingsCompanyId($request, false);
        $departmentId = $request->query('department_id', null);

        $assignedCompanyIds = $user->getAssignedCompanyIds();
        $companies = $user->isAdmin()
            ? \App\Models\Company::select('id', 'name')->get()
            : \App\Models\Company::whereIn('id', $assignedCompanyIds)->select('id', 'name')->get();
        $departments = $user->isAdmin()
            ? \App\Models\Department::select('id', 'name')->get()
            : \App\Models\Department::whereIn('company_id', $assignedCompanyIds)->select('id', 'name')->get();

        $settings = $this->getModuleSettings('payroll', $companyId, $departmentId);

        return Inertia::render('Settings/PayrollSettings', [
            'settings' => $settings,
            'companies' => $companies,
            'departments' => $departments,
            'selected_company_id' => $companyId ? (int) $companyId : null,
            'selected_department_id' => $departmentId ? (int) $departmentId : null,
            'is_admin' => $user->isAdmin(),
        ]);
    }

    public function updatePayrollSettings(Request $request)
    {
        $this->authorizeSettingsWrite();
        $validated = $request->validate([
            'scope_type' => 'nullable|in:global,company,department',
            'company_id' => 'nullable|exists:companies,id',
            'department_id' => 'nullable|exists:departments,id',
            'pay_period' => 'nullable|in:weekly,bi-weekly,monthly',
            'salary_calculation_method' => 'nullable|in:attendance,fixed',
            'overtime_calculation_mode' => 'nullable|string',
            'overtime_rate_multiplier' => 'nullable|numeric|min:0',
            'overtime_morning_multiplier' => 'nullable|numeric|min:0',
            'overtime_day_multiplier' => 'nullable|numeric|min:0',
            'overtime_evening_multiplier' => 'nullable|numeric|min:0',
            'overtime_night_multiplier' => 'nullable|numeric|min:0',
            'overtime_holiday_multiplier' => 'nullable|numeric|min:0',
            'payroll_overtime_rate' => 'nullable|numeric|min:0',
            'default_working_hours_per_day' => 'nullable|integer|min:0',
            'default_working_days_per_month' => 'nullable|integer|min:0',
            'loan_deduction_priority' => 'nullable|integer|min:1',
            'advance_deduction_priority' => 'nullable|integer|min:1',
            'tax_calculation_method' => 'nullable|in:percentage,slab',
            'tax_percentage' => 'nullable|numeric|min:0|max:100',
            'provident_fund_percentage' => 'nullable|numeric|min:0|max:100',
            'salary_slip_template' => 'nullable|string',
            'salary_slip_stamp' => 'nullable|image|mimes:png,jpg,jpeg,webp|max:2048',
            'salary_slip_show_photo' => 'nullable|boolean',
            'salary_slip_show_charts' => 'nullable|boolean',
            'salary_slip_format' => 'nullable|in:classic,corporate',
            'salary_slip_payment_display' => 'nullable|in:mode_only,full_details',
            'payment_methods' => 'nullable|string',
            'default_payment_method' => 'nullable|string',
            'appraisal_letter_header' => 'nullable|string|max:255',
            'appraisal_letter_signatory_name' => 'nullable|string|max:255',
            'appraisal_letter_signatory_title' => 'nullable|string|max:255',
            'appraisal_letter_footer_text' => 'nullable|string|max:1000',
            'appraisal_letter_send_email' => 'nullable|boolean',
        ]);

        $user = auth()->user();
        $scopeType = $request->input('scope_type', $user->isAdmin() ? 'global' : 'company');
        if (!$user->isAdmin() && $scopeType === 'global') {
            abort(403, 'Unauthorized. Only Super Admin can modify global payroll settings.');
        }

        $companyId = ($scopeType === 'company' || $scopeType === 'department')
            ? ($user->isAdmin() ? ($request->input('company_id') ?: null) : $this->resolveSettingsCompanyId($request, true))
            : null;
        if (!$user->isAdmin() && !$companyId) {
            abort(403, 'Unauthorized. Branch context is required.');
        }
        $departmentId = $scopeType === 'department' ? ($request->input('department_id') ?: null) : null;

        if ($request->hasFile('salary_slip_stamp')) {
            $oldStamp = Setting::get('salary_slip_stamp', null, $companyId, $departmentId);
            if ($oldStamp && Storage::disk('public')->exists($oldStamp)) {
                Storage::disk('public')->delete($oldStamp);
            }
            $stampPath = $request->file('salary_slip_stamp')->store('branding', 'public');
            Setting::set('salary_slip_stamp', $stampPath, 'payroll', 'string', $companyId, $departmentId);
            unset($validated['salary_slip_stamp']);
        }

        unset($validated['scope_type'], $validated['company_id'], $validated['department_id']);

        foreach ($validated as $key => $value) {
            Setting::set($key, $value, 'payroll', $this->getSettingType($value), $companyId, $departmentId);
        }

        return back()->with('success', 'Payroll settings updated successfully!');
    }

    // ==================== Training Settings ====================

    public function trainingSettings()
    {
        $companyId = $this->resolveSettingsCompanyId();

        $settings = $this->getModuleSettings('training', $companyId);

        return Inertia::render('Settings/TrainingSettings', [
            'settings' => $settings,
        ]);
    }

    public function updateTrainingSettings(Request $request)
    {
        $this->authorizeSettingsWrite();
        $validated = $request->validate([
            'certificate_auto_generation' => 'nullable|boolean',
            'minimum_attendance_percentage' => 'nullable|integer|min:0|max:100',
            'evaluation_required' => 'nullable|boolean',
            'passing_score_percentage' => 'nullable|integer|min:0|max:100',
            'certificate_validity_months' => 'nullable|integer|min:0',
            'expiry_reminder_days' => 'nullable|integer|min:0',
            'assignment_notification' => 'nullable|boolean',
            'session_reminder_hours' => 'nullable|integer|min:0',
        ]);

        $companyId = $this->resolveSettingsCompanyId($request, true);

        foreach ($validated as $key => $value) {
            Setting::set($key, $value, 'training', $this->getSettingType($value), $companyId);
        }

        return back()->with('success', 'Training settings updated successfully!');
    }

    // ==================== Task Settings ====================

    public function taskSettings()
    {
        $companyId = $this->resolveSettingsCompanyId();

        $settings = $this->getModuleSettings('task', $companyId);

        return Inertia::render('Settings/TaskSettings', [
            'settings' => $settings,
        ]);
    }

    public function updateTaskSettings(Request $request)
    {
        $this->authorizeSettingsWrite();
        $validated = $request->validate([
            'default_task_priority' => 'nullable|in:low,medium,high,urgent',
            'auto_assignment_enabled' => 'nullable|boolean',
            'task_overdue_notification' => 'nullable|boolean',
            'reminder_days_before_due' => 'nullable|integer|min:0',
            'allow_task_rejection' => 'nullable|boolean',
            'require_completion_notes' => 'nullable|boolean',
            'time_tracking_mandatory' => 'nullable|boolean',
            'subtask_inherit_priority' => 'nullable|boolean',
        ]);

        $companyId = $this->resolveSettingsCompanyId($request, true);

        foreach ($validated as $key => $value) {
            Setting::set($key, $value, 'task', $this->getSettingType($value), $companyId);
        }

        return back()->with('success', 'Task settings updated successfully!');
    }

    // ==================== Project Settings ====================

    public function projectSettings()
    {
        $companyId = $this->resolveSettingsCompanyId();

        $settings = $this->getModuleSettings('project', $companyId);

        return Inertia::render('Settings/ProjectSettings', [
            'settings' => $settings,
        ]);
    }

    public function updateProjectSettings(Request $request)
    {
        $this->authorizeSettingsWrite();
        $validated = $request->validate([
            'default_visibility' => 'nullable|in:public,private',
            'budget_tracking_enabled' => 'nullable|boolean',
            'budget_alert_threshold' => 'nullable|integer|min:0|max:100',
            'milestone_notifications' => 'nullable|boolean',
            'completion_requires_all_tasks' => 'nullable|boolean',
            'project_time_tracking' => 'nullable|boolean',
            'default_member_role' => 'nullable|in:member,viewer,lead',
        ]);

        $companyId = $this->resolveSettingsCompanyId($request, true);

        foreach ($validated as $key => $value) {
            Setting::set($key, $value, 'project', $this->getSettingType($value), $companyId);
        }

        return back()->with('success', 'Project settings updated successfully!');
    }

    // ==================== Grievance Settings ====================

    public function grievanceSettings()
    {
        $companyId = $this->resolveSettingsCompanyId();

        $settings = $this->getModuleSettings('grievance', $companyId);

        return Inertia::render('Settings/GrievanceSettings', [
            'settings' => $settings,
        ]);
    }

    public function updateGrievanceSettings(Request $request)
    {
        $this->authorizeSettingsWrite();
        $validated = $request->validate([
            'response_sla_hours' => 'nullable|integer|min:0',
            'escalation_enabled' => 'nullable|boolean',
            'escalation_after_hours' => 'nullable|integer|min:0',
            'anonymous_submission_allowed' => 'nullable|boolean',
            'require_evidence_attachment' => 'nullable|boolean',
            'auto_close_after_days' => 'nullable|integer|min:0',
            'notify_on_status_change' => 'nullable|boolean',
            'warning_letter_types' => 'nullable|array',
            'warning_letter_types.*' => 'string|distinct|max:255',
            'grievance_categories' => 'nullable|array',
            'grievance_categories.*' => 'string|distinct|max:255',
        ]);

        $companyId = $this->resolveSettingsCompanyId($request, true);

        foreach ($validated as $key => $value) {
            Setting::set($key, $value, 'grievance', $this->getSettingType($value), $companyId);
        }

        return back()->with('success', 'Grievance settings updated successfully!');
    }

    // ==================== Document Settings ====================

    public function documentSettings()
    {
        $companyId = $this->resolveSettingsCompanyId();

        $settings = $this->getModuleSettings('document', $companyId);

        return Inertia::render('Settings/DocumentSettings', [
            'settings' => $settings,
        ]);
    }

    public function updateDocumentSettings(Request $request)
    {
        $this->authorizeSettingsWrite();
        $validated = $request->validate([
            'expiry_notification_days' => 'nullable|integer|min:0',
            'second_reminder_days' => 'nullable|integer|min:0',
            'retention_period_years' => 'nullable|integer|min:0',
            'require_verification' => 'nullable|boolean',
            'max_file_size_mb' => 'nullable|integer|min:1',
            'allowed_file_types' => 'nullable|array',
            'auto_archive_expired' => 'nullable|boolean',
        ]);

        $companyId = $this->resolveSettingsCompanyId($request, true);

        foreach ($validated as $key => $value) {
            Setting::set($key, $value, 'document', $this->getSettingType($value), $companyId);
        }

        return back()->with('success', 'Document settings updated successfully!');
    }

    // ==================== Loan Settings ====================

    public function loanSettings()
    {
        $companyId = $this->resolveSettingsCompanyId();

        $settings = $this->getModuleSettings('loan', $companyId);

        return Inertia::render('Settings/LoanSettings', [
            'settings' => $settings,
        ]);
    }

    public function updateLoanSettings(Request $request)
    {
        $this->authorizeSettingsWrite();
        $validated = $request->validate([
            'max_loan_amount' => 'nullable|numeric|min:0',
            'maximum_active_loans' => 'nullable|integer|min:0',
            'interest_rate_default' => 'nullable|numeric|min:0|max:100',
            'max_tenure_months' => 'nullable|integer|min:1',
            'approval_workflow_level' => 'nullable|integer|min:1',
        ]);

        $companyId = $this->resolveSettingsCompanyId($request, true);

        foreach ($validated as $key => $value) {
            Setting::set($key, $value, 'loan', $this->getSettingType($value), $companyId);
        }

        return back()->with('success', 'Loan settings updated successfully!');
    }

    // ==================== Employee Settings ====================

    public function employeeSettings()
    {
        $companyId = $this->resolveSettingsCompanyId();

        $settings = $this->getModuleSettings('employee', $companyId);

        return Inertia::render('Settings/EmployeeSettings', [
            'settings' => $settings,
        ]);
    }

    public function updateEmployeeSettings(Request $request)
    {
        $this->authorizeSettingsWrite();
        $validated = $request->validate([
            'employee_code_prefix' => 'nullable|string|max:20|regex:/^[A-Za-z0-9\-_:\/]*$/',
            'default_probation_months' => 'nullable|integer|min:0',
            'retirement_age' => 'nullable|integer|min:0',
            'allow_duplicate_mobile' => 'nullable|boolean',
            'allow_duplicate_email' => 'nullable|boolean',
        ]);

        $companyId = $this->resolveSettingsCompanyId($request, true);

        foreach ($validated as $key => $value) {
            Setting::set($key, $value, 'employee', $this->getSettingType($value), $companyId);
        }

        return back()->with('success', 'Employee settings updated successfully!');
    }

    // ==================== Integration Settings ====================

    /**
     * Fields that contain sensitive secrets/tokens — mask their values before
     * sending to the frontend (to prevent API credential leakage via Inertia props).
     */
    private const INTEGRATION_SECRET_FIELDS = [
        'whatsapp_api_token',
        'sms_api_token',
        'twilio_token',
        'vonage_api_secret',
        'infobip_api_key',
        'messagebird_access_key',
        'plivo_auth_token',
    ];

    public function integrationSettings()
    {
        $companyId = $this->resolveSettingsCompanyId();

        $settings = $this->getModuleSettings('integration', $companyId);

        // Mask secrets: replace real token value with '***' placeholder.
        // The update method below will ignore '***' values so existing secrets are preserved.
        foreach (self::INTEGRATION_SECRET_FIELDS as $field) {
            if (!empty($settings[$field])) {
                $settings[$field] = '***';
            }
        }

        return Inertia::render('Settings/IntegrationSettings', [
            'settings' => $settings,
        ]);
    }

    public function updateIntegrationSettings(Request $request)
    {
        $this->authorizeSettingsWrite();
        $validated = $request->validate([
            'roster_send_email'    => 'nullable|boolean',
            'roster_send_whatsapp' => 'nullable|boolean',
            'roster_send_sms'      => 'nullable|boolean',
            'loan_send_email'      => 'nullable|boolean',
            'loan_send_whatsapp'   => 'nullable|boolean',
            'loan_send_sms'        => 'nullable|boolean',
            'pin_failed_send_email'=> 'nullable|boolean',
            'pin_failed_send_sms'  => 'nullable|boolean',
            'whatsapp_provider' => 'nullable|string|in:custom,twilio,vonage,infobip,messagebird,plivo,meta',
            'whatsapp_api_url' => 'nullable|string|max:255',
            'whatsapp_api_token' => 'nullable|string|max:2000',
            'whatsapp_sender_number' => 'nullable|string|max:255',
            'meta_phone_number_id' => 'nullable|string|max:255',
            'meta_waba_id' => 'nullable|string|max:255',
            'whatsapp_template_name' => 'nullable|string|max:255',
            'whatsapp_loan_template_name' => 'nullable|string|max:255',
            'whatsapp_template_language' => 'nullable|string|max:255',
            'whatsapp_loan_template_language' => 'nullable|string|max:255',
            
            'sms_provider' => 'nullable|string|in:custom,twilio,vonage,infobip,messagebird,plivo',
            'sms_api_url' => 'nullable|string|max:255',
            'sms_api_token' => 'nullable|string|max:1000',
            'sms_sender_id' => 'nullable|string|max:255',
            'sms_template_roster' => 'nullable|string|max:2000',
            'sms_template_id_roster' => 'nullable|string|max:255',
            'sms_template_loan' => 'nullable|string|max:2000',
            'sms_template_id_loan' => 'nullable|string|max:255',
            
            // Twilio
            'twilio_sid' => 'nullable|string|max:255',
            'twilio_token' => 'nullable|string|max:1000',
            'twilio_sms_from' => 'nullable|string|max:255',
            'twilio_whatsapp_from' => 'nullable|string|max:255',

            // Vonage
            'vonage_api_key' => 'nullable|string|max:255',
            'vonage_api_secret' => 'nullable|string|max:1000',
            'vonage_sms_from' => 'nullable|string|max:255',
            'vonage_whatsapp_from' => 'nullable|string|max:255',

            // InfoBip
            'infobip_base_url' => 'nullable|string|max:255',
            'infobip_api_key' => 'nullable|string|max:1000',
            'infobip_sms_from' => 'nullable|string|max:255',
            'infobip_whatsapp_from' => 'nullable|string|max:255',

            // MessageBird
            'messagebird_access_key' => 'nullable|string|max:1000',
            'messagebird_sms_from' => 'nullable|string|max:255',
            'messagebird_whatsapp_from' => 'nullable|string|max:255',

            // Plivo
            'plivo_auth_id' => 'nullable|string|max:255',
            'plivo_auth_token' => 'nullable|string|max:1000',
            'plivo_sms_from' => 'nullable|string|max:255',
            'plivo_whatsapp_from' => 'nullable|string|max:255',
        ]);

        foreach (['whatsapp_api_url', 'sms_api_url', 'infobip_base_url'] as $urlField) {
            if (!empty($validated[$urlField]) && !\App\Services\UrlSafetyService::isSafeExternalUrl($validated[$urlField])) {
                return back()->withErrors([
                    $urlField => 'URL must use HTTPS and point to a public external host.',
                ])->withInput();
            }
        }

        $companyId = $this->resolveSettingsCompanyId($request, true);

        foreach ($validated as $key => $value) {
            // Skip masked placeholder '***' for secret fields — preserve the existing stored secret.
            if ($value === '***' && in_array($key, self::INTEGRATION_SECRET_FIELDS)) {
                continue;
            }
            Setting::set($key, $value, 'integration', $this->getSettingType($value), $companyId);
        }

        return back()->with('success', 'Integration settings updated successfully!');
    }

    // ==================== Offboarding Settings ====================

    public function offboardingSettings()
    {
        $companyId = $this->resolveSettingsCompanyId();

        $settings = $this->getModuleSettings('offboarding', $companyId);

        // Ensure robust defaults
        $defaults = [
            'relieving_letter_template' => 'relieving_letter',
            'offboarding_send_email' => true,
            'offboarding_send_sms' => false,
            'minimum_notice_days' => 30,
            'require_asset_clearance' => true,
            'require_finance_clearance' => true,
            'require_exit_interview' => true,
            'auto_archive_employee_on_complete' => true,
            'relieving_letter_signatory_name' => Setting::get('app_name', config('app.name', 'Earth Doha Group')) . ' Management',
            'relieving_letter_signatory_title' => 'Head of Human Resources',
        ];
        $settings = array_merge($defaults, $settings);

        $availableTemplates = [
            [
                'value' => 'relieving_letter',
                'label' => 'Standard (Clean A4)',
                'badge' => 'Default',
                'badgeColor' => 'blue',
                'description' => 'Clean, minimal A4 certificate with official company header, details grid, and authorized signatory line.',
                'features' => ['Universal acceptance', 'Single-page compact format', 'Standard verification note']
            ],
            [
                'value' => 'relieving_letter_classic',
                'label' => 'Classic (Formal / Legal)',
                'badge' => 'Legal & Formal',
                'badgeColor' => 'emerald',
                'description' => 'Formal framed certificate with double border, legal declaration, clearance certifications, and official seal imprint.',
                'features' => ['Double decorative border', 'Formal legal phrasing', 'Explicit clearance verification']
            ],
            [
                'value' => 'relieving_letter_modern',
                'label' => 'Modern (Executive Branded)',
                'badge' => 'Executive',
                'badgeColor' => 'purple',
                'description' => 'Contemporary executive design with branded navy header bar, structured stat pills, and verification code badge.',
                'features' => ['Deep navy corporate header', 'Service timeline metrics', 'Certificate verification ID']
            ],
            [
                'value' => 'relieving_letter_comprehensive',
                'label' => 'Comprehensive (Full Clearance Audit)',
                'badge' => 'Audit & Multi-Dept',
                'badgeColor' => 'amber',
                'description' => 'Detailed multi-department clearance certificate with department sign-offs (IT, HR, Finance, Facilities) and formal discharge.',
                'features' => ['Multi-department clearance grid', 'Assets & dues sign-off', 'Comprehensive discharge clause']
            ],
        ];

        return Inertia::render('Settings/OffboardingSettings', [
            'settings' => $settings,
            'availableTemplates' => $availableTemplates,
        ]);
    }

    public function updateOffboardingSettings(Request $request)
    {
        $this->authorizeSettingsWrite();
        $allowedTemplates = ['relieving_letter', 'relieving_letter_classic', 'relieving_letter_modern', 'relieving_letter_comprehensive'];

        $validated = $request->validate([
            'relieving_letter_template' => ['required', 'string', \Illuminate\Validation\Rule::in($allowedTemplates)],
            'offboarding_send_email' => 'nullable|boolean',
            'offboarding_send_sms' => 'nullable|boolean',
            'pin_failed_send_email' => 'nullable|boolean',
            'pin_failed_send_sms' => 'nullable|boolean',
            'minimum_notice_days' => 'nullable|integer|min:0|max:365',
            'require_asset_clearance' => 'nullable|boolean',
            'require_finance_clearance' => 'nullable|boolean',
            'require_exit_interview' => 'nullable|boolean',
            'auto_archive_employee_on_complete' => 'nullable|boolean',
            'relieving_letter_signatory_name' => 'nullable|string|max:255',
            'relieving_letter_signatory_title' => 'nullable|string|max:255',
        ]);

        $companyId = $this->resolveSettingsCompanyId($request, true);

        foreach ($validated as $key => $value) {
            Setting::set($key, $value, 'offboarding', $this->getSettingType($value), $companyId);
        }

        return back()->with('success', 'Offboarding settings updated successfully!');
    }

    public function previewRelievingLetterTemplate(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !in_array($user->role, ['admin', 'hr'])) {
            abort(403, 'Unauthorized.');
        }

        $allowed = ['relieving_letter', 'relieving_letter_classic', 'relieving_letter_modern', 'relieving_letter_comprehensive'];
        $template = $request->query('template', 'relieving_letter');
        if (!in_array($template, $allowed)) {
            $template = 'relieving_letter';
        }

        $companyId = $this->resolveSettingsCompanyId($request, true);
        $company = $companyId ? \App\Models\Company::find($companyId) : \App\Models\Company::first();

        if (!$company) {
            $company = (object) [
                'id' => 1,
                'name' => Setting::get('app_name', config('app.name', 'Earth Doha Group')),
                'address' => 'Corporate Tower, West Bay, Doha, Qatar',
                'email' => 'hr@earthdoha.com',
                'phone' => '+974 4400 1234',
                'website' => url('/'),
                'logo' => null,
            ];
        }

        $sampleDept = (object) ['name' => 'Engineering & Technology'];

        $sampleEmployee = (object) [
            'id' => 9999,
            'employee_code' => 'ED-1088',
            'name' => 'Alexander Vance',
            'email' => 'alexander.vance@example.com',
            'phone' => '+974 5512 3456',
            'gender' => 'male',
            'designation' => 'Lead Software Architect',
            'joined_date' => now()->subYears(3)->subMonths(4)->toDateString(),
            'department' => $sampleDept,
            'company' => $company,
        ];

        $sampleOffboarding = (object) [
            'id' => 9999,
            'request_number' => 'OFF-2026-0042',
            'separation_reason' => 'resignation',
            'proposed_last_working_day' => now()->toDateString(),
            'actual_last_working_day' => now()->toDateString(),
            'notice_period_days' => 30,
            'notice_pay_applicable' => false,
            'notice_pay_amount' => 0,
            'remarks' => 'Employee has completed all project handovers and returned company assets in good condition.',
            'status' => 'completed',
            'employee' => $sampleEmployee,
            'employee_id' => 9999,
            'created_at' => now()->subDays(30),
            'updated_at' => now(),
        ];

        $signatoryName = Setting::get('relieving_letter_signatory_name', 'Authorized Signatory', $companyId);
        $signatoryTitle = Setting::get('relieving_letter_signatory_title', 'Human Resources & People Operations', $companyId);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.' . $template, [
            'offboarding' => $sampleOffboarding,
            'employee' => $sampleEmployee,
            'company' => $company,
            'signatoryName' => $signatoryName,
            'signatoryTitle' => $signatoryTitle,
        ])->setPaper('a4', 'portrait');

        return $pdf->stream("Sample_Relieving_Letter_{$template}.pdf");
    }

    // ==================== Expense Settings ====================

    public function expenseSettings()
    {
        $companyId = $this->resolveSettingsCompanyId();

        $settings = $this->getModuleSettings('expense', $companyId);

        // Defaults
        $defaults = [
            'default_reimbursement_method' => 'payroll',
            'require_finance_approval'     => true,
            'allow_direct_payment'         => true,
            'allow_payroll_settlement'     => true,
            'policy_violation_auto_flag'   => true,
        ];
        $settings = array_merge($defaults, $settings);

        return Inertia::render('Settings/ExpenseSettings', [
            'settings' => $settings,
        ]);
    }

    public function updateExpenseSettings(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR()) {
            abort(403, 'Unauthorized. Only Admin or HR can modify expense settings.');
        }

        $validated = $request->validate([
            'default_reimbursement_method' => 'required|in:payroll,direct_payment,accounts_payable',
            'require_finance_approval'     => 'nullable|boolean',
            'allow_direct_payment'         => 'nullable|boolean',
            'allow_payroll_settlement'     => 'nullable|boolean',
            'policy_violation_auto_flag'   => 'nullable|boolean',
        ]);

        $companyId = $this->resolveSettingsCompanyId($request, true);

        foreach ($validated as $key => $value) {
            Setting::set($key, $value, 'expense', $this->getSettingType($value), $companyId);
        }

        // Keep unfinalised/pending claims aligned with the newly selected default channel
        if (!empty($validated['default_reimbursement_method'])) {
            \App\Models\ExpenseClaim::whereIn('status', ['draft', 'submitted', 'manager_approved'])
                ->when($companyId, fn($q) => $q->where('company_id', $companyId))
                ->update(['reimbursement_method' => $validated['default_reimbursement_method']]);
        }

        return back()->with('success', 'Expense settings updated successfully!');
    }

    // ==================== Helper Methods ====================

    /**
     * Get all settings for a specific module/category with global fallback.
     */
    private function getModuleSettings($category, $companyId = null, $departmentId = null)
    {
        // 1. Fetch global settings first
        $globalSettings = Setting::byCategory($category)
            ->whereNull('company_id')
            ->whereNull('department_id')
            ->get();

        $result = [];
        foreach ($globalSettings as $setting) {
            $result[$setting->key] = $setting->getValue();
        }

        // 2. Overlay company-specific settings if companyId provided
        if ($companyId !== null) {
            $companySettings = Setting::byCategory($category)
                ->where('company_id', $companyId)
                ->whereNull('department_id')
                ->get();

            foreach ($companySettings as $setting) {
                $result[$setting->key] = $setting->getValue();
            }
        }

        // 3. Overlay department-specific settings if departmentId provided
        if ($departmentId !== null) {
            $deptSettings = Setting::byCategory($category)
                ->where('department_id', $departmentId)
                ->get();

            foreach ($deptSettings as $setting) {
                $result[$setting->key] = $setting->getValue();
            }
        }

        return $result;
    }

    /**
     * Determine the setting type based on value.
     */
    private function getSettingType($value)
    {
        if (is_bool($value)) {
            return 'boolean';
        }
        if (is_numeric($value)) {
            return 'number';
        }
        if (is_array($value)) {
            return 'json';
        }
        return 'string';
    }
}
