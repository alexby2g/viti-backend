<?php

namespace App\Support;

use App\Models\Usuario;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AdminTwoFactor
{
    private const TABLE = 'nexora_admin_two_factor';

    public static function isEnabled(Usuario $user): bool
    {
        if (!$user->isSuperAdmin()) return false;
        if (!Schema::hasTable(self::TABLE)) {
            abort_if(config('nexora_security.two_factor_enrollment'), 503, 'El almacenamiento de autenticación de dos factores no está disponible.');
            return false;
        }
        return DB::table(self::TABLE)->where('user_id', $user->id)->whereNotNull('enabled_at')->exists();
    }

    public static function start(Usuario $user): string
    {
        return DB::transaction(function () use ($user) {
            Usuario::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $row = DB::table(self::TABLE)->where('user_id', $user->id)->lockForUpdate()->first();
            abort_if($row?->enabled_at, 409, 'La autenticación de dos factores ya está activa.');
            $secret = AdminTotp::newSecret();
            DB::table(self::TABLE)->updateOrInsert(['user_id'=>$user->id], [
                'secret_ciphertext'=>Crypt::encryptString($secret),
                'pending_until'=>now()->addMinutes(10), 'enabled_at'=>null,
                'last_step'=>null,'recovery_hashes'=>null,'created_at'=>now(),'updated_at'=>now(),
            ]);
            return $secret;
        });
    }

    public static function confirm(Usuario $user, string $code): array
    {
        return DB::transaction(function () use ($user, $code) {
            $row = DB::table(self::TABLE)->where('user_id',$user->id)->lockForUpdate()->first();
            abort_unless($row && !$row->enabled_at && $row->pending_until &&
                \Illuminate\Support\Carbon::parse($row->pending_until)->isFuture(), 422, 'La configuración caducó. Iníciala nuevamente.');
            $step = AdminTotp::matchingStep(Crypt::decryptString($row->secret_ciphertext), $code, now()->timestamp);
            abort_if($step === null, 422, 'Código incorrecto. Verifica la hora de tu dispositivo.');
            [$codes,$hashes] = self::newRecoveryCodes($user);
            DB::table(self::TABLE)->where('user_id',$user->id)->update([
                'enabled_at'=>now(),'pending_until'=>null,'last_step'=>$step,
                'recovery_hashes'=>json_encode($hashes, JSON_THROW_ON_ERROR),'updated_at'=>now(),
            ]);
            return $codes;
        });
    }

    public static function verify(Usuario $user, string $code): bool
    {
        return DB::transaction(function () use ($user, $code) {
            $row = DB::table(self::TABLE)->where('user_id',$user->id)->lockForUpdate()->first();
            if (!$row || !$row->enabled_at) return false;
            return self::consume($user,$row,$code);
        });
    }

    private static function consume(Usuario $user, object $row, string $code): bool
    {
        $code = strtoupper(trim($code));
        if (preg_match('/^[0-9]{6}$/D',$code)) {
            $step = AdminTotp::matchingStep(Crypt::decryptString($row->secret_ciphertext),$code,now()->timestamp,
                $row->last_step === null ? null : (int) $row->last_step);
            if ($step === null) return false;
            DB::table(self::TABLE)->where('user_id',$user->id)->update(['last_step'=>$step,'updated_at'=>now()]);
            return true;
        }
        $code = str_replace('-', '', $code);
        if (!preg_match('/^[A-F0-9]{24}$/D', $code)) return false;
        $hashes = json_decode((string)$row->recovery_hashes,true,512,JSON_THROW_ON_ERROR) ?: [];
        $digest = self::recoveryDigest($user,$code);
        foreach ($hashes as $index=>$hash) {
            if (!hash_equals($hash,$digest)) continue;
            unset($hashes[$index]);
            DB::table(self::TABLE)->where('user_id',$user->id)->update([
                'recovery_hashes'=>json_encode(array_values($hashes),JSON_THROW_ON_ERROR),'updated_at'=>now(),
            ]);
            return true;
        }
        return false;
    }

    public static function regenerate(Usuario $user,string $code): array
    {
        return DB::transaction(function () use ($user,$code) {
            $row = DB::table(self::TABLE)->where('user_id',$user->id)->lockForUpdate()->first();
            abort_unless($row?->enabled_at && self::consume($user,$row,$code),422,'Código de verificación incorrecto o ya utilizado.');
            [$codes,$hashes] = self::newRecoveryCodes($user);
            DB::table(self::TABLE)->where('user_id',$user->id)->update(['recovery_hashes'=>json_encode($hashes,JSON_THROW_ON_ERROR),'updated_at'=>now()]);
            return $codes;
        });
    }

    public static function disable(Usuario $user,string $code): void
    {
        DB::transaction(function () use ($user,$code) {
            $row = DB::table(self::TABLE)->where('user_id',$user->id)->lockForUpdate()->first();
            abort_unless($row?->enabled_at && self::consume($user,$row,$code),422,'Código de verificación incorrecto o ya utilizado.');
            DB::table(self::TABLE)->where('user_id',$user->id)->delete();
        });
    }

    private static function newRecoveryCodes(Usuario $user): array
    {
        $codes=[]; $hashes=[];
        for ($i=0;$i<8;$i++) {
            $raw=strtoupper(bin2hex(random_bytes(12)));
            $codes[]=implode('-',str_split($raw,6));
            $hashes[]=self::recoveryDigest($user,$raw);
        }
        return [$codes,$hashes];
    }

    private static function recoveryDigest(Usuario $user,string $code): string
    {
        return hash_hmac('sha256','nexora-recovery:'.$user->id.':'.$code,(string)config('app.key'));
    }
}
