<?php
declare(strict_types=1);

namespace Worktime;

final class Auth
{
    private const COST = 12;
    private const DUMMY = '$2y$12$uPanxOgz8HvvpN6E8nvBFeYMrzMuffR918OzQmSLvqzf8Xz4tx2ou';
    private const INVALID = 'Вход не выполнен. Проверьте данные или попробуйте позже.';

    public function __construct(private Database $db, private Clock $clock)
    {
    }

    public static function password(string $value): string
    {
        if (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value) < 12 || strlen($value) > 72 || str_contains($value, "\0")) {
            throw new Problem(422, 'Пароль должен содержать минимум 12 символов и не более 72 байт.');
        }
        return password_hash($value, PASSWORD_BCRYPT, ['cost' => self::COST]);
    }

    public static function temporary(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function ip(array $server, array $trusted): string
    {
        $address = $server['REMOTE_ADDR'] ?? '';
        if (in_array($address, $trusted, true)) {
            $forwarded = explode(',', $server['HTTP_X_FORWARDED_FOR'] ?? '');
            foreach (array_reverse($forwarded) as $candidate) {
                $candidate = trim($candidate);
                if (filter_var($candidate, FILTER_VALIDATE_IP) && !in_array($candidate, $trusted, true)) {
                    return $candidate;
                }
            }
        }
        return $address;
    }

    public function login(string $rawEmail, string $value, string $address): array
    {
        $email = Input::email($rawEmail);
        $email = strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
        $ip = inet_pton($address) ?: inet_pton('0.0.0.0');
        $now = $this->clock->now();
        $threshold = Calendar::sql($now - 900);
        $attempt = $this->db->one('SELECT * FROM login_attempts WHERE email=? AND ip=?', [$email, $ip]);
        if ($attempt && $attempt['window_started_at'] > $threshold && $attempt['failures'] >= 5) {
            throw new Problem(401, self::INVALID);
        }
        $user = $email === '' ? null : $this->db->one('SELECT * FROM users WHERE email=?', [$email]);
        $allowedValue = strlen($value) <= 72 && !str_contains($value, "\0");
        $verified = password_verify($allowedValue ? $value : '', $user['password_hash'] ?? self::DUMMY);
        $newHash = $allowedValue && $verified && $user
            && password_needs_rehash($user['password_hash'], PASSWORD_BCRYPT, ['cost' => self::COST])
                ? password_hash($value, PASSWORD_BCRYPT, ['cost' => self::COST]) : null;

        $fresh = $this->db->transaction(function () use ($user, $email, $ip, $allowedValue, $verified, $newHash) {
            $fresh = $user ? $this->db->one('SELECT * FROM users WHERE id=? FOR UPDATE', [$user['id']]) : null;
            $this->db->query('INSERT IGNORE INTO login_attempts VALUES (?,?,?,0)', [$email, $ip, Calendar::sql($this->clock->now())]);
            $attempt = $this->db->one('SELECT * FROM login_attempts WHERE email=? AND ip=? FOR UPDATE', [$email, $ip]);
            $now = $this->clock->now();
            $stamp = Calendar::sql($now);
            $expired = $attempt['window_started_at'] <= Calendar::sql($now - 900);
            if (!$expired && $attempt['failures'] >= 5) {
                return null;
            }
            if (!$allowedValue || !$verified || !$fresh || $fresh['status'] !== 'active'
                || !hash_equals($fresh['password_hash'], $user['password_hash'])
                || ($fresh['must_change'] && ($fresh['temporary_until'] ?? '') <= $stamp)) {
                $this->db->query('UPDATE login_attempts SET failures=?,window_started_at=? WHERE email=? AND ip=?',
                    [$expired ? 1 : $attempt['failures'] + 1, $expired ? $stamp : $attempt['window_started_at'], $email, $ip]);
                return null;
            }
            if ($newHash !== null) {
                $this->db->query('UPDATE users SET password_hash=? WHERE id=?', [$newHash, $fresh['id']]);
            }
            $this->db->query('DELETE FROM login_attempts WHERE email=? AND ip=?', [$email, $ip]);
            return $fresh;
        });
        return $fresh ?? throw new Problem(401, self::INVALID);
    }

    public function change(array $actor, string $old, string $new): int
    {
        $hash = self::password($new);
        if (strlen($old) > 72 || str_contains($old, "\0") || !password_verify($old, $actor['password_hash'])) {
            throw new Problem(422, 'Текущий пароль указан неверно.');
        }
        if ($new === $old) {
            throw new Problem(422, 'Укажите другой пароль.');
        }
        return $this->db->transaction(function () use ($actor, $hash) {
            $user = $this->db->one('SELECT * FROM users WHERE id=? FOR UPDATE', [$actor['id']]);
            if (!$user || $user['status'] !== 'active' || $user['auth_version'] !== $actor['auth_version']
                || $user['password_hash'] !== $actor['password_hash']
                || ($user['must_change'] && $user['temporary_until'] <= Calendar::sql($this->clock->now()))) {
                throw new Problem(401, 'Войдите снова.');
            }
            $this->db->query('UPDATE users SET password_hash=?,must_change=0,temporary_until=NULL,auth_version=auth_version+1 WHERE id=?',
                [$hash, $user['id']]);
            return (int)$user['auth_version'] + 1;
        });
    }
}
