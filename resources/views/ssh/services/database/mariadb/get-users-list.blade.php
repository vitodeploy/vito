if ! sudo mariadb --raw -e "SELECT u.User,
       u.Host,
       ELT(MIN(p.level), 'read', 'write', 'admin') as Permission,
       group_concat(distinct p.TABLE_SCHEMA SEPARATOR '\t') as Privileges
FROM mysql.user u
LEFT JOIN (
    SELECT MIN(GRANTEE) as GRANTEE,
           MIN(TABLE_SCHEMA) as TABLE_SCHEMA,
           CASE
               WHEN REPLACE(MIN(TABLE_SCHEMA), CHAR(92), '') IN ('information_schema', 'performance_schema', 'mysql', 'sys') THEN NULL
               WHEN SUM(PRIVILEGE_TYPE IN ('SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'DROP', 'REFERENCES', 'INDEX', 'ALTER', 'CREATE TEMPORARY TABLES', 'LOCK TABLES', 'EXECUTE', 'CREATE VIEW', 'SHOW VIEW', 'CREATE ROUTINE', 'ALTER ROUTINE', 'EVENT', 'TRIGGER', 'DELETE HISTORY')) = 19 THEN 3
               WHEN SUM(PRIVILEGE_TYPE IN ('SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'INDEX', 'LOCK TABLES', 'REFERENCES', 'SHOW VIEW', 'TRIGGER', 'CREATE VIEW', 'EXECUTE')) = 13 THEN 2
               ELSE 1
           END as level
    FROM information_schema.SCHEMA_PRIVILEGES
    WHERE TABLE_SCHEMA NOT REGEXP '[[:cntrl:]]'
    GROUP BY CAST(GRANTEE AS BINARY), CAST(TABLE_SCHEMA AS BINARY)
    HAVING SUM(PRIVILEGE_TYPE = 'SELECT') = 1
) p ON p.GRANTEE = concat('\'', u.User, '\'', '@', '\'', u.Host, '\'')
WHERE u.is_role = 'N' AND concat(u.User, u.Host) NOT REGEXP '[[:cntrl:]]'
GROUP BY u.User, u.Host;";
then
    echo 'VITO_SSH_ERROR' && exit 1
fi
