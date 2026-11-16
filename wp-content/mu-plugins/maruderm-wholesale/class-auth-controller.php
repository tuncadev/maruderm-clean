<?php

namespace Maruderm\Wholesale;

defined('ABSPATH') || exit;

final class AuthController
{
    public const SESSION_PREFIX = 'Maruderm Wholesale Session';

    public function __construct(private \Maruderm\Auth\ApplicationPasswordGuard $lock) {}

    public function boot(): void
    {
        add_action('rest_api_init', [$this, 'routes']);
    }

    public function routes(): void
    {
        foreach (['login', 'register'] as $action) {
            register_rest_route('maruderm-wholesale/v1', '/' . $action, [
                'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => [$this, $action],
            ]);
        }
        register_rest_route('maruderm-wholesale/v1', '/logout', [
            'methods' => 'POST', 'permission_callback' => [$this, 'authenticated'], 'callback' => [$this, 'logout'],
        ]);
    }

    public function authenticated(): true|\WP_Error
    {
        return get_current_user_id() > 0 ? true : $this->error('wholesale_login_required', 401);
    }

    public function login(\WP_REST_Request $request): array|\WP_Error
    {
        $input = $this->input($request, ['identifier', 'password']);
        if (is_wp_error($input)) { return $input; }
        if (empty($input['identifier']) || empty($input['password']) || strlen($input['identifier']) > 320) {
            return $this->error('wholesale_invalid_credentials', 400);
        }
        if (! wp_is_application_passwords_available()) { return $this->error('wholesale_auth_unavailable', 503); }
        $user = wp_authenticate($input['identifier'], $input['password']);
        return is_wp_error($user) ? $this->error('wholesale_invalid_credentials', 401) : $this->issue($user);
    }

    public function register(\WP_REST_Request $request): array|\WP_Error
    {
        $input = $this->input($request, ['email', 'password', 'firstName', 'lastName']);
        if (is_wp_error($input)) { return $input; }
        $email = sanitize_email($input['email'] ?? '');
        if (! is_email($email) || strlen($email) > 254 || strlen($input['password'] ?? '') < 8
            || strlen($input['firstName'] ?? '') > 200 || strlen($input['lastName'] ?? '') > 200) {
            return $this->error('wholesale_invalid_registration', 400);
        }
        if (! wp_is_application_passwords_available() || ! function_exists('wc_create_new_customer')
            || ! function_exists('maruderm_unique_username_from_email')) {
            return $this->error('wholesale_auth_unavailable', 503);
        }
        if (email_exists($email)) { return $this->error('wholesale_email_exists', 409); }
        // Reuse retail's identity convention, never its session issuer/pruning group.
        $id = wc_create_new_customer($email, maruderm_unique_username_from_email($email), $input['password'], [
            'first_name' => sanitize_text_field($input['firstName'] ?? ''),
            'last_name' => sanitize_text_field($input['lastName'] ?? ''),
        ]);
        if (is_wp_error($id)) { return $this->error('wholesale_registration_failed', 400); }
        $user = get_userdata((int) $id);
        return $user instanceof \WP_User ? $this->issue($user) : $this->error('wholesale_auth_unavailable', 503);
    }

    public function logout(\WP_REST_Request $request): array|\WP_Error
    {
        $permission = $this->authenticated();
        if (is_wp_error($permission)) { return $permission; }
        $input = $this->input($request, ['uuid']);
        if (is_wp_error($input)) { return $input; }
        $uuid = rest_get_authenticated_app_password();
        if (! is_string($uuid) || $uuid === '' || ! hash_equals($uuid, $input['uuid'] ?? '')) {
            return $this->error('wholesale_session_mismatch', 403);
        }
        return $this->lock->run(get_current_user_id(), function () use ($uuid): array|\WP_Error {
            $item = \WP_Application_Passwords::get_user_application_password(get_current_user_id(), $uuid);
            if (! is_array($item) || ! self::isWholesaleSession($item)) {
                return $this->error('wholesale_session_mismatch', 403);
            }
            $deleted = \WP_Application_Passwords::delete_application_password(get_current_user_id(), $uuid);
            return $deleted === true ? ['success' => true] : $this->error('wholesale_logout_failed', 503);
        });
    }

    public static function isWholesaleSession(array $item): bool
    {
        return is_string($item['name'] ?? null) && str_starts_with($item['name'], self::SESSION_PREFIX . ' ');
    }

    private function issue(\WP_User $user): array|\WP_Error
    {
        return $this->lock->run((int) $user->ID, function () use ($user): array|\WP_Error {
            $created = \WP_Application_Passwords::create_new_application_password($user->ID, [
                'name' => self::SESSION_PREFIX . ' ' . gmdate('Y-m-d H:i:s'),
            ]);
            if (is_wp_error($created)) { return $this->error('wholesale_auth_unavailable', 503); }
            [$password, $item] = $created;
            $older = array_values(array_filter(
                \WP_Application_Passwords::get_user_application_passwords($user->ID),
                static fn (array $existing): bool => self::isWholesaleSession($existing) && $existing['uuid'] !== $item['uuid']
            ));
            usort($older, static fn (array $a, array $b): int => $a['created'] <=> $b['created']);
            while (count($older) >= 5) {
                $oldest = array_shift($older);
                if (\WP_Application_Passwords::delete_application_password($user->ID, $oldest['uuid']) !== true) {
                    \WP_Application_Passwords::delete_application_password($user->ID, $item['uuid']);
                    return $this->error('wholesale_auth_unavailable', 503);
                }
            }
            return ['success' => true, 'user' => [
                'id' => (int) $user->ID, 'email' => $user->user_email, 'username' => $user->user_login,
                'displayName' => $user->display_name, 'firstName' => $user->first_name, 'lastName' => $user->last_name,
            ], 'credentials' => ['username' => $user->user_login, 'appPassword' => $password, 'uuid' => $item['uuid']]];
        });
    }

    private function input(\WP_REST_Request $request, array $allowed): array|\WP_Error
    {
        $input = $request->get_json_params();
        if (! is_array($input) || ! $input || array_is_list($input) || array_diff(array_keys($input), $allowed)) {
            return $this->error('wholesale_invalid_auth_input', 400);
        }
        foreach ($input as $value) {
            if (! is_string($value) || strlen($value) > 4096) { return $this->error('wholesale_invalid_auth_input', 400); }
        }
        return $input;
    }

    private function error(string $code, int $status): \WP_Error
    {
        return new \WP_Error($code, $code, ['status' => $status]);
    }
}
