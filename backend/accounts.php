<?php
declare(strict_types=1);

// The imported accounts retain formatted numbers; newly registered numbers use digits.
const PHONE_MATCH = "a.login_phone = ?";
const STAFF_PROFILE = " FROM EMPLOYEE e JOIN USER_ACCOUNT a ON a.account_id=e.account_id
    WHERE e.employee_id=? AND e.employment_status='Active' AND a.account_status='ACTIVE'";
function staffWorkspaces(int $id): array {
    $roles = query(db('sd_auth'), 'SELECT j.role_name FROM EMPLOYEE_ROLE er JOIN JOB_ROLE j ON j.role_id=er.role_id
        JOIN EMPLOYEE e ON e.employee_id=er.employee_id JOIN USER_ACCOUNT a ON a.account_id=e.account_id
        WHERE e.employee_id=? AND e.employment_status=\'Active\' AND a.account_status=\'ACTIVE\'', [$id])->fetchAll(PDO::FETCH_COLUMN);
    $manager = (bool)array_intersect($roles, ['Shift Supervisor','General Manager']);
    $available = ['manager' => $manager, 'host' => $manager || in_array('Host / Hostess',$roles,true),
        'server' => $manager || in_array('Server',$roles,true),
        'checkout' => $manager || (bool)array_intersect($roles,['Cashier','Server']),
        'kitchen' => $manager || (bool)array_intersect($roles,['Line Cook','Pastry Chef','Bartender']),
        'staff' => (bool)$roles];
    return array_keys(array_filter($available));
}

function sessionUser(): ?array {
    $user=$_SESSION['identity']??null;
    if (!$user) return null;
    if ($user['role']==='guest') {
        try { return identity('guest'); }
        catch (RequestError $error) { if ($error->getCode()===401) return null; throw $error; }
    }
    $allowed=staffWorkspaces($user['id']);
    if (!$allowed) {unset($_SESSION['identity']);return null;}
    $user['workspaces']=$allowed;
    if (!in_array($user['role'],$allowed,true)) $user['role']=$allowed[0];
    return $_SESSION['identity']=$user;
}
function identity(string $role): array {
    $user = $_SESSION['identity'] ?? null;
    if (!$user) reject(401, 'Please sign in to continue.');
    if ($role !== 'guest') {
        if ($user['role'] === 'guest' || !in_array($role,staffWorkspaces($user['id']),true)) reject(403, 'This account cannot open this workspace.');
        return $user;
    }
    if ($user['role'] !== 'guest') reject(403, 'Sign in with your guest account.');
    $check = "SELECT 1 FROM CUSTOMER c JOIN USER_ACCOUNT a ON a.account_id=c.account_id
            WHERE c.customer_id=? AND a.account_status='ACTIVE'";
    if (!query(db('sd_auth'), $check, [$user['id']])->fetchColumn()) {
        unset($_SESSION['identity']);
        reject(401, 'Please sign in again to continue.');
    }
    return $user;
}

function registerGuest(array $input): array {
    $name = field($input, 'name', 100);
    $phone = phoneNumber(field($input, 'phone', 32));
    $email = field($input, 'email', 254);
    $password = $input['password'] ?? '';
    if ($name === '' || !is_string($password) || mb_strlen($password) < 6 || strlen($password) > 72 || str_contains($password, "\0")) {
        reject(422, 'Enter your name and a password of at least 6 characters and at most 72 bytes.');
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) reject(422, 'Enter a valid email address.');
    $hash = password_hash($password, PASSWORD_BCRYPT);
    $pdo = db('sd_auth');
    // Serialize the normalized phone and optional email checks against the legacy rows.
    $user = withLock($pdo, 'SmartDine:web:registration', function () use ($pdo, $input, $name, $phone, $email, $hash) {
        return transaction($pdo, function () use ($pdo, $input, $name, $phone, $email, $hash) {
            if (query($pdo, 'SELECT 1 FROM USER_ACCOUNT a WHERE ' . PHONE_MATCH . ' LIMIT 1', [$phone])->fetchColumn()) {
                reject(409, 'This phone number is already registered. Sign in or use a different number.');
            }
            if ($email !== '' && query($pdo, 'SELECT 1 FROM CUSTOMER WHERE email = ? LIMIT 1', [$email])->fetchColumn()) {
                reject(409, 'This email is already in use.');
            }
            query($pdo, 'INSERT INTO USER_ACCOUNT (phone, username, password) VALUES (?, ?, ?)', [$phone, $name, $hash]);
            query($pdo, 'INSERT INTO CUSTOMER (account_id, name, email) VALUES (?, ?, ?)', [$pdo->lastInsertId(), $name, $email ?: null]);
            $customer = (int)$pdo->lastInsertId();
            query($pdo, 'INSERT INTO CUSTOMER_PHONE (customer_id, phone) VALUES (?, ?)', [$customer, $phone]);
            if (($input['joinRewards'] ?? false) === true) {
                query($pdo, 'INSERT INTO MEMBERSHIP (customer_id) VALUES (?)', [$customer]);
            }
            return ['role' => 'guest', 'id' => $customer, 'name' => $name, 'phone' => $phone];
        });
    });
    $signedIn = ($input['autoLogin'] ?? false) === true;
    if ($signedIn) signIn($user);
    return ['signedIn' => $signedIn];
}

function login(array $input, bool $staff): array {
    $pdo = db('sd_auth');
    $password = $input['password'] ?? null;
    if (!is_string($password) || $password === '' || strlen($password) > 72 || str_contains($password, "\0")) {
        reject(401, 'Incorrect sign-in details.');
    }
    if ($staff) {
        if (!preg_match('/^(?:EMP)?([1-9]\d{0,9})$/iD', field($input, 'employee', 16), $match)) {
            reject(401, 'Incorrect employee ID or password.');
        }
        $account = query($pdo, 'SELECT e.employee_id AS id, e.employee_name AS name, a.password' . STAFF_PROFILE, [$match[1]])->fetch();
    } else {
        $phone = phoneNumber(field($input, 'phone', 32));
        $account = query($pdo, "SELECT c.customer_id AS id, c.name, a.phone, a.password
            FROM USER_ACCOUNT a JOIN CUSTOMER c ON c.account_id=a.account_id
            WHERE a.account_status='ACTIVE' AND " . PHONE_MATCH, [$phone])->fetch();
    }
    if (!$account || !password_verify($password, $account['password'])) reject(401, 'Incorrect sign-in details.');
    $role = 'guest';
    $workspaces = ['guest'];
    if ($staff) {
        $workspaces = staffWorkspaces((int)$account['id']);
        $role = $input['workspace'] ?? ($workspaces[0] ?? '');
        if (!in_array($role, $workspaces, true)) reject(403, 'This employee is not assigned to the requested workspace.');
    }
    $user = ['role' => $role, 'workspaces' => $workspaces, 'id' => (int)$account['id'], 'name' => $account['name']];
    if (!$staff) $user['phone'] = $account['phone'];
    signIn($user);
    return ['signedIn' => true, 'workspace' => $role];
}
