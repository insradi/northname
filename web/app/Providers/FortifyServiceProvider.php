<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Models\User;
use App\Privacy\IpAddress;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::redirectUserForTwoFactorAuthenticationUsing(RedirectIfTwoFactorAuthenticatable::class);

        Fortify::authenticateUsing(function (Request $request): ?User {
            $user = User::query()->where('email', Str::lower((string) $request->input('email')))->first();

            // Somebody nobody knows takes as long to turn away as somebody with a wrong password, so the time says nothing about
            // which addresses have an account (P51).
            $isRight = Hash::check((string) $request->input('password'), $user->password ?? self::nobodysPassword());

            if ($user === null || ! $isRight) {
                return null;
            }

            // Staff sign in only through /admin, where two-factor authentication is enforced. A customer who closed their
            // account (P57) can't sign in again.
            if ($user->is_staff || $user->isClosed()) {
                return null;
            }

            return $user;
        });

        Fortify::loginView(fn () => view('auth.login'));
        Fortify::registerView(fn () => view('auth.register'));
        Fortify::requestPasswordResetLinkView(fn () => view('auth.forgot-password'));
        Fortify::resetPasswordView(fn (Request $request) => view('auth.reset-password', ['request' => $request]));
        Fortify::verifyEmailView(fn () => view('auth.verify-email'));
        Fortify::twoFactorChallengeView(fn () => view('auth.two-factor-challenge'));
        Fortify::confirmPasswordView(fn () => view('auth.confirm-password'));

        // An address is counted as the account it leads to, which Fortify looks up: the database finds one account under many
        // spellings of its address, and each of them would otherwise have tries of its own. A place is one subscriber's network, not
        // one of its many addresses.
        RateLimiter::for('login', function (Request $request): array {
            $account = sha1(Str::beforeLast(app(LoginRateLimiter::class)->throttleKeyFor($request), '|'));
            $place = self::place($request);
            $limits = [
                Limit::perMinute(5)->by("login:{$account}|{$place}"),
                // One place that tries many accounts (P51).
                Limit::perHour(100)->by("login-place:{$place}"),
            ];

            // And one account that is tried from many places. Whoever comes from where it was used last isn't held up by the others.
            if (! self::isKnownPlace((string) $request->input('email'), $place)) {
                $limits[] = Limit::perHour(30)->by("login-account:{$account}");
            }

            return $limits;
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by('two-factor:'.($request->session()->get('login.id') ?? self::place($request)));
        });

        // Applied to every Fortify route (config/fortify.php middleware).
        RateLimiter::for('auth-forms', function (Request $request): array {
            $limits = [Limit::perMinute(30)->by('auth:'.self::place($request))];

            // These two write to an address that somebody typed.
            if ($request->isMethod('POST') && $request->is('register', 'forgot-password')) {
                $limits[] = Limit::perHour(20)->by('auth-mail:'.$request->path().':'.self::place($request));
            }

            return $limits;
        });
    }

    private static function place(Request $request): string
    {
        return IpAddress::subscriber((string) $request->ip());
    }

    /**
     * Where the account was signed in to last, or where its password was chosen anew today.
     */
    private static function isKnownPlace(string $email, string $place): bool
    {
        $user = User::query()->where('email', Str::lower(trim($email)))->first(['id', 'last_login_ip']);

        return $user !== null
            && ((is_string($user->last_login_ip) && IpAddress::subscriber($user->last_login_ip) === $place) || Cache::has(self::newPasswordAt($user, $place)));
    }

    /**
     * Whoever has just chosen a new password with the link in our email is let in from there, however many others are guessing.
     */
    public static function newPasswordAt(User $user, string $place): string
    {
        return "new-password:{$user->id}:{$place}";
    }

    private static function nobodysPassword(): string
    {
        return Cache::rememberForever('nobodys-password:'.(int) config('hashing.bcrypt.rounds', 12), fn (): string => Hash::make(Str::random(40)));
    }
}
