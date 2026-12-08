<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Support\Audit;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * Time-based one-time passwords (RFC 6238, the 6-digit codes of Google Authenticator,
 * Microsoft Authenticator, Authy...) plus single-use recovery codes.
 *
 * Lifecycle: begin() stores an UNCONFIRMED secret → confirm() proves the user's app works
 * and returns recovery codes once → verify()/useRecoveryCode() at every login.
 */
class TotpMfa
{
    public function __construct(private readonly Google2FA $google2fa) {}

    /**
     * Start (or restart) setup: new secret, not yet active.
     *
     * @return array{secret: string, otpauth_url: string, qr_svg: string}
     */
    public function begin(User $user): array
    {
        $secret = $this->google2fa->generateSecretKey(32);

        $user->forceFill([
            'mfa_secret' => $secret,
            'mfa_confirmed_at' => null,
            'mfa_recovery_codes' => null,
            'mfa_last_used_step' => null,
        ])->save();

        $url = $this->google2fa->getQRCodeUrl(config('uhc.mfa.issuer'), $user->email, $secret);

        return [
            'secret' => $secret,
            'otpauth_url' => $url,
            'qr_svg' => $this->qrSvg($url),
        ];
    }

    /**
     * Activate MFA after the user typed a valid code from their app.
     *
     * @return list<string>|null plain recovery codes (shown once), or null if the code was wrong
     */
    public function confirm(User $user, string $code): ?array
    {
        if ($user->mfa_secret === null || $user->hasMfaEnabled() || ! $this->verify($user, $code)) {
            return null;
        }

        return DB::transaction(function () use ($user) {
            $codes = $this->newRecoveryCodes();
            $user->forceFill([
                'mfa_confirmed_at' => now(),
                'mfa_recovery_codes' => array_map($this->hashCode(...), $codes),
            ])->save();

            Audit::record('auth.mfa_enabled', $user);

            return $codes;
        });
    }

    /**
     * Check a 6-digit code. Each code works once: the accepted time step is stored with a
     * conditional UPDATE, so two parallel requests with the same code can't both pass.
     */
    public function verify(User $user, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code);
        if ($user->mfa_secret === null || ! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $step = $this->google2fa->verifyKeyNewer($user->mfa_secret, $code, $user->mfa_last_used_step ?? 0);
        if (! is_int($step)) {
            return false;
        }

        $updated = DB::table('users')
            ->where('id', $user->id)
            ->where(fn ($q) => $q->whereNull('mfa_last_used_step')->orWhere('mfa_last_used_step', '<', $step))
            ->update(['mfa_last_used_step' => $step]);

        if ($updated !== 1) {
            return false;
        }

        $user->mfa_last_used_step = $step;
        $user->syncOriginalAttribute('mfa_last_used_step');

        return true;
    }

    /** Consume one recovery code (single use, row-locked). */
    public function useRecoveryCode(User $user, string $code): bool
    {
        $hash = $this->hashCode($this->normalizeRecoveryCode($code));

        return DB::transaction(function () use ($user, $hash) {
            /** @var User $locked */
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $remaining = $locked->mfa_recovery_codes ?? [];

            $index = null;
            foreach ($remaining as $i => $stored) {
                if (hash_equals($stored, $hash)) {
                    $index = $i;
                    break;
                }
            }

            if ($index === null || ! $locked->hasMfaEnabled()) {
                return false;
            }

            unset($remaining[$index]);
            $locked->forceFill(['mfa_recovery_codes' => array_values($remaining)])->save();
            $user->setRawAttributes($locked->getAttributes(), true);

            Audit::record('auth.mfa_recovery_code_used', $locked, null, ['remaining' => count($remaining)], actorId: $locked->id);

            return true;
        });
    }

    /** @return list<string> */
    public function regenerateRecoveryCodes(User $user): array
    {
        return DB::transaction(function () use ($user) {
            $codes = $this->newRecoveryCodes();
            $user->forceFill(['mfa_recovery_codes' => array_map($this->hashCode(...), $codes)])->save();
            Audit::record('auth.mfa_recovery_codes_regenerated', $user);

            return $codes;
        });
    }

    public function disable(User $user, string $action = 'auth.mfa_disabled', ?string $reason = null, ?int $actorId = null): void
    {
        DB::transaction(function () use ($user, $action, $reason, $actorId) {
            $user->forceFill([
                'mfa_secret' => null,
                'mfa_recovery_codes' => null,
                'mfa_confirmed_at' => null,
                'mfa_last_used_step' => null,
            ])->save();

            Audit::record($action, $user, reason: $reason, actorId: $actorId);
        });
    }

    public function remainingRecoveryCodes(User $user): int
    {
        return count($user->mfa_recovery_codes ?? []);
    }

    // ---------------------------------------------------------------- internals

    /** @return list<string> e.g. "K7Q2M-9XW4P" (50 bits of entropy each) */
    private function newRecoveryCodes(): array
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O/1/I confusion
        $codes = [];
        for ($i = 0; $i < (int) config('uhc.mfa.recovery_codes', 8); $i++) {
            $raw = '';
            for ($j = 0; $j < 10; $j++) {
                $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $codes[] = substr($raw, 0, 5).'-'.substr($raw, 5);
        }

        return $codes;
    }

    private function normalizeRecoveryCode(string $code): string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));

        return strlen($clean) === 10 ? substr($clean, 0, 5).'-'.substr($clean, 5) : $clean;
    }

    /** Keyed hash: a leaked DB dump alone can't be used to test guesses offline. */
    private function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    private function qrSvg(string $url): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(192, 1), new SvgImageBackEnd));

        return Str::after($writer->writeString($url), "\n"); // drop the XML prolog for inline use
    }
}
