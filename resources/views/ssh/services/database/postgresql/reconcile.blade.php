@php
    $id = fn (string $name): string => \App\Support\Sql::identifier($name, '"');
    $text = fn (string $value): string => 'E'.\App\Support\Sql::literal($value);
    $exists = fn (string $role): string => 'EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = '.$text($role).')';
    $gexec = fn (array $columns, string $condition): string => 'SELECT '.implode(', ', $columns).' '.$condition."\n\\gexec\n";
    $fromDatabase = 'FROM pg_catalog.pg_database d WHERE d.datname = pg_catalog.current_database()';
    $ownerDefault = fn (string $action, string $username): string => "pg_catalog.format('ALTER DEFAULT PRIVILEGES FOR ROLE %I IN SCHEMA public {$action} %I', pg_catalog.pg_get_userbyid(d.datdba), ".$text($username).')';
    $db = $id($database);
    $major = (int) $version;
    $rosterNames = array_column($users, 'username');
    $revokeSql = '';
    $sql = '';

    foreach ($scrubUsers as $scrubUser) {
        $role = $id($scrubUser);
        $scrub = $gexec(array_map($text, [
            "REVOKE ALL PRIVILEGES ON ALL TABLES IN SCHEMA public FROM {$role} CASCADE",
            "REVOKE ALL PRIVILEGES ON ALL SEQUENCES IN SCHEMA public FROM {$role} CASCADE",
            "REVOKE ALL PRIVILEGES ON ALL FUNCTIONS IN SCHEMA public FROM {$role} CASCADE",
            "REVOKE ALL PRIVILEGES ON DATABASE {$db} FROM {$role} CASCADE",
            "REVOKE ALL ON SCHEMA public FROM {$role} CASCADE",
        ]), 'WHERE '.$exists($scrubUser));
        foreach ($revokeCreators as $revokeCreator) {
            $scrub .= $gexec(array_map(
                fn (string $kind): string => $text('ALTER DEFAULT PRIVILEGES FOR ROLE '.$id($revokeCreator)." IN SCHEMA public REVOKE ALL ON {$kind} FROM {$role}"),
                ['TABLES', 'SEQUENCES', 'FUNCTIONS']
            ), 'WHERE '.$exists($scrubUser).' AND '.$exists($revokeCreator));
        }
        $scrub .= $gexec(array_map(
            fn (string $kind): string => $ownerDefault("REVOKE ALL ON {$kind} FROM", $scrubUser),
            ['TABLES', 'SEQUENCES', 'FUNCTIONS']
        ), $fromDatabase.' AND '.$exists($scrubUser));
        if (in_array($scrubUser, $rosterNames, true)) {
            $sql .= $scrub;
        } else {
            $revokeSql .= $scrub;
        }
    }

    foreach ($users as $user) {
        $username = $user['username'];
        $permission = $user['permission'];
        $role = $id($username);
        $tablePrivileges = match ($permission) {
            'read' => 'SELECT',
            'write' => 'SELECT, INSERT, UPDATE, DELETE, REFERENCES, TRIGGER',
            default => 'ALL PRIVILEGES',
        };
        $sequencePrivileges = match ($permission) {
            'read' => 'SELECT',
            'write' => 'USAGE, SELECT, UPDATE',
            default => 'ALL PRIVILEGES',
        };
        $functionPrivileges = match ($permission) {
            'read' => null,
            'write' => 'EXECUTE',
            default => 'ALL PRIVILEGES',
        };
        $databasePrivileges = $permission === 'admin' ? 'ALL PRIVILEGES' : 'CONNECT';
        $kinds = array_filter(['TABLES' => $tablePrivileges, 'SEQUENCES' => $sequencePrivileges, 'FUNCTIONS' => $functionPrivileges]);

        if (! empty($user['owner'])) {
            $sql .= 'GRANT '.$id($user['owner'])." TO {$role};\n";
            $sql .= "ALTER ROLE {$role} IN DATABASE {$db} SET role TO ".$text($user['owner']).";\n";
        }
        $sql .= "GRANT {$databasePrivileges} ON DATABASE {$db} TO {$role};\n";
        if ($permission === 'read' || $permission === 'write') {
            $sql .= "GRANT USAGE ON SCHEMA public TO {$role};\n";
        }
        if ($permission === 'write' && $major >= 15) {
            $sql .= "GRANT CREATE ON SCHEMA public TO {$role};\n";
        }
        if ($permission !== 'read' && $permission !== 'write' && $major >= 15) {
            $sql .= "GRANT USAGE, CREATE ON SCHEMA public TO {$role};\n";
        }
        foreach ($kinds as $kind => $privileges) {
            $sql .= "GRANT {$privileges} ON ALL {$kind} IN SCHEMA public TO {$role};\n";
        }
        foreach ($grantCreators as $grantCreator) {
            foreach ($kinds as $kind => $privileges) {
                $sql .= 'ALTER DEFAULT PRIVILEGES FOR ROLE '.$id($grantCreator)." IN SCHEMA public GRANT {$privileges} ON {$kind} TO {$role};\n";
            }
        }
        $sql .= $gexec(array_map(
            fn (string $kind, string $privileges): string => $ownerDefault("GRANT {$privileges} ON {$kind} TO", $username),
            array_keys($kinds),
            $kinds
        ), $fromDatabase);
    }
    $sql = "SELECT pg_catalog.pg_advisory_lock(pg_catalog.hashtext('vito-privileges'));\n{$revokeSql}BEGIN;\n{$sql}COMMIT;\n";
@endphp
if ! echo {{ base64_encode($sql) }} | base64 -d | sudo -u postgres psql -v ON_ERROR_STOP=1 -d {!! escapeshellarg(\App\Support\Sql::postgresConnection($database)) !!}; then
    echo 'VITO_SSH_ERROR' && exit 1
fi

echo 'Privileges synced'
