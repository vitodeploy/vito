if ! sudo mariadb --raw -e "SELECT u.User,
       u.Host,
       (SELECT group_concat(distinct p.TABLE_SCHEMA SEPARATOR '\t')
        FROM information_schema.SCHEMA_PRIVILEGES p
        WHERE p.GRANTEE = concat('\'', u.User, '\'', '@', '\'', u.Host, '\'')
            AND p.TABLE_SCHEMA NOT REGEXP '[[:cntrl:]]') as Privileges
FROM mysql.user u
WHERE concat(u.User, u.Host) NOT REGEXP '[[:cntrl:]]';";
then
    echo 'VITO_SSH_ERROR' && exit 1
fi
