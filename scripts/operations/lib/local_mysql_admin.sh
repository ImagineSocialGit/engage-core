#!/usr/bin/env bash
# Local bootstrap only. Probe before issuing any DDL; never retry partially executed SQL.
select_local_mysql_admin() {
  echo 'Checking workstation sudo authorization for local MySQL.' >&2
  sudo -v || return 1
  LOCAL_MYSQL_ADMIN=(sudo mysql --protocol=socket --user=root --skip-password)
  if "${LOCAL_MYSQL_ADMIN[@]}" --batch --skip-column-names -e 'SELECT 1' >/dev/null 2>&1; then
    echo 'Local MySQL: using privileged socket authentication.' >&2
    return 0
  fi
  echo 'Local MySQL socket authentication unavailable. MySQL administrator password required; it is not stored.' >&2
  LOCAL_MYSQL_ADMIN=(sudo mysql --protocol=socket --user=root -p)
}

local_mysql_admin() {
  "${LOCAL_MYSQL_ADMIN[@]}" "$@"
}
