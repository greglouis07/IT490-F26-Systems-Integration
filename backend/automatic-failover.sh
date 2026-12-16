#!/bin/bash
set -uo pipefail

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$DIR/automatic-failover.conf"
mkdir -p "$WORK_DIR"
DETAIL_LOG="${LOG_FILE%.log}-detail.log"

log() { echo "$(date '+%m-%d %H:%M:%S') $*" | tee -a "$LOG_FILE"; }
detail() { echo "$(date '+%m-%d %H:%M:%S') $*" >> "$DETAIL_LOG"; }

lsql() { mysql -N -B -e "$1"; }
lraw() { mysql -e "$1"; }
rsql() { MYSQL_PWD="$ADMIN_PASS" mysql -h "$PRIMARY_HOST" -P "$PRIMARY_PORT" -u "$ADMIN_USER" --connect-timeout=5 -N -B -e "$1"; }
rraw() { MYSQL_PWD="$ADMIN_PASS" mysql -h "$PRIMARY_HOST" -P "$PRIMARY_PORT" -u "$ADMIN_USER" --connect-timeout=5 -e "$1"; }

field() { awk -v k="$1" 'match($0, "^[[:space:]]*" k ": ") {print substr($0, RLENGTH+1); exit}'; }
lfield() { lraw "SHOW REPLICA STATUS\G" 2>/dev/null | field "$1"; }
rfield() { rraw "SHOW REPLICA STATUS\G" 2>/dev/null | field "$1"; }

primary_alive() {
    mysqladmin --no-defaults --connect-timeout=3 -h "$PRIMARY_HOST" -P "$PRIMARY_PORT" \
        -u healthcheck ping >/dev/null 2>&1
}

get_state() { if [[ -f "$STATE_FILE" ]]; then cat "$STATE_FILE"; else echo NORMAL; fi; }
set_state() { echo "$1" > "$STATE_FILE"; log "State: $1"; }

app_dbs() {
    lsql "SHOW DATABASES" | grep -Ev '^(information_schema|mysql|performance_schema|sys)$'
}

set_db_host() {
    local ip="$1"
    if [[ ! -f "$INI_FILE" ]]; then
        log "WARNING: $INI_FILE not found, app was NOT switched to $ip"
        return 1
    fi
    cp -p "$INI_FILE" "$INI_FILE.pre-switch.bak" 2>>"$DETAIL_LOG"
    sed -i -E "s/^(\s*DB_HOST\s*=\s*).*/\1\"$ip\"/" "$INI_FILE"
    grep -n '^DB_HOST' "$INI_FILE" >> "$DETAIL_LOG"
    if systemctl restart "$APP_SERVICE" 2>>"$DETAIL_LOG"; then
        log "App now points at $ip ($APP_SERVICE restarted)"
    else
        log "WARNING: app config now points at $ip but $APP_SERVICE did not restart on this machine"
    fi
}

promote_standby() {
    log "FAILOVER: promoting standby"
    if [[ "$FENCE_VIA_SSH" == "yes" ]]; then
        ssh -o BatchMode=yes -o ConnectTimeout=5 "$PRIMARY_SSH_USER@$PRIMARY_HOST" \
            "sudo -n systemctl stop mysql" >>"$DETAIL_LOG" 2>&1 || detail "SSH fence did not work (host likely down)"
    fi

    lraw "SHOW REPLICA STATUS\G" 2>&1 \
        | grep -E "Source_Log_File|Read_Source_Log_Pos|Exec_Source_Log_Pos|Replica_IO_Running|Replica_SQL_Running|Last_.*Error" \
        >> "$DETAIL_LOG"

    lsql "STOP REPLICA IO_THREAD;" 2>>"$DETAIL_LOG"
    local waited=0
    while (( waited < APPLY_TIMEOUT )); do
        [[ "$(lfield Replica_SQL_Running_State)" == *"has read all relay log"* ]] && break
        sleep 1; ((waited++))
    done
    (( waited >= APPLY_TIMEOUT )) && log "WARNING: standby did not finish applying received data, a few recent changes may be missing"

    lsql "STOP REPLICA; RESET REPLICA ALL; SET PERSIST super_read_only=OFF; SET PERSIST read_only=OFF;" 2>>"$DETAIL_LOG"

    if [[ "$(lsql 'SELECT @@read_only, @@super_read_only;')" != $'0\t0' ]]; then
        log "ERROR: standby is still read-only after promotion, needs manual attention"
        set_state MANUAL
        return 1
    fi
    set_state FAILED_OVER
    set_db_host "$STANDBY_HOST"
    log "FAILOVER DONE: standby is now the main db"
}

fence_old_primary() {
    if rsql "SET PERSIST read_only=ON;" >>"$DETAIL_LOG" 2>&1; then
        log "Old primary is back and locked read-only"
    else
        log "WARNING: could not lock old primary read-only"
    fi
}

resync_old_primary() {
    log "RESYNC: rebuilding old primary from the standby"
    if ! rsql "SELECT 1;" >/dev/null 2>>"$DETAIL_LOG"; then
        log "ERROR: cannot log in to old primary as $ADMIN_USER (check ADMIN_PASS and the account host)"
        return 1
    fi
    fence_old_primary

    local ts; ts="$(date +%Y%m%d-%H%M%S)"
    local backup="$WORK_DIR/old-primary-before-resync-$ts.sql"
    local dump="$WORK_DIR/standby-snapshot-$ts.sql"

    if ! MYSQL_PWD="$ADMIN_PASS" mysqldump -h "$PRIMARY_HOST" -P "$PRIMARY_PORT" -u "$ADMIN_USER" \
            --all-databases --single-transaction --routines --events --triggers > "$backup" 2>>"$DETAIL_LOG"; then
        log "ERROR: backup of old primary failed, not touching it"
        return 1
    fi
    log "Old primary backup saved: $backup"

    local dbs; dbs="$(app_dbs | tr '\n' ' ')"
    detail "Dumping from standby: $dbs"
    if ! mysqldump --single-transaction --source-data=2 --routines --events --triggers \
            --databases $dbs > "$dump" 2>>"$DETAIL_LOG"; then
        log "ERROR: dump from standby failed"
        return 1
    fi

    local line file pos
    line="$(grep -m1 'CHANGE REPLICATION SOURCE' "$dump")"
    file="$(sed -E "s/.*SOURCE_LOG_FILE='([^']+)'.*/\1/" <<<"$line")"
    pos="$(sed -E "s/.*SOURCE_LOG_POS=([0-9]+).*/\1/" <<<"$line")"
    if [[ -z "$file" || -z "$pos" || "$file" == "$line" ]]; then
        log "ERROR: could not read binlog coordinates from the dump"
        return 1
    fi
    detail "Snapshot coordinates on standby: $file / $pos"

    rsql "STOP REPLICA; RESET REPLICA ALL;" >>"$DETAIL_LOG" 2>&1
    for db in $dbs; do rsql "DROP DATABASE IF EXISTS \`$db\`;" >>"$DETAIL_LOG" 2>&1; done
    if ! MYSQL_PWD="$ADMIN_PASS" mysql -h "$PRIMARY_HOST" -P "$PRIMARY_PORT" -u "$ADMIN_USER" < "$dump" 2>>"$DETAIL_LOG"; then
        log "ERROR: loading the snapshot onto the old primary failed"
        return 1
    fi

    if ! rsql "CHANGE REPLICATION SOURCE TO SOURCE_HOST='$STANDBY_HOST', SOURCE_PORT=3306,
               SOURCE_USER='$REPL_USER', SOURCE_PASSWORD='$REPL_PASS',
               SOURCE_LOG_FILE='$file', SOURCE_LOG_POS=$pos, GET_SOURCE_PUBLIC_KEY=1;
               START REPLICA;" >>"$DETAIL_LOG" 2>&1; then
        log "ERROR: could not start replication on old primary (does $REPL_USER exist on the standby for host $PRIMARY_HOST?)"
        return 1
    fi
    rsql "SET PERSIST super_read_only=ON; SET PERSIST read_only=ON;" >>"$DETAIL_LOG" 2>&1

    sleep 3
    detail "Old primary replica: IO=$(rfield Replica_IO_Running) SQL=$(rfield Replica_SQL_Running) lag=$(rfield Seconds_Behind_Source)"
    set_state SYNCING
}

check_sync() {
    [[ "$(rfield Replica_IO_Running)" == "Yes" && "$(rfield Replica_SQL_Running)" == "Yes" \
       && "$(rfield Seconds_Behind_Source)" == "0" ]]
}

unfreeze_standby() { lsql "SET PERSIST super_read_only=OFF; SET PERSIST read_only=OFF;" >>"$DETAIL_LOG" 2>&1; }

failback() {
    if [[ "$(get_state)" != "SYNCING" ]]; then log "Failback needs state SYNCING (state is $(get_state))"; return 1; fi
    if ! check_sync; then log "Old primary is not caught up yet, not switching"; return 1; fi

    log "FAILBACK: pausing writes and waiting for old primary to catch up"
    lsql "SET PERSIST super_read_only=ON; SET PERSIST read_only=ON;" >>"$DETAIL_LOG" 2>&1
    local file pos
    read -r file pos < <(lsql "SHOW BINARY LOG STATUS" | awk '{print $1, $2}')
    detail "Standby frozen at $file / $pos"

    local waited=0 ok=0
    while (( waited < SYNC_TIMEOUT )); do
        if [[ "$(rfield Relay_Source_Log_File)" == "$file" && "$(rfield Exec_Source_Log_Pos)" == "$pos" \
              && "$(rfield Replica_SQL_Running_State)" == *"has read all relay log"* ]]; then ok=1; break; fi
        sleep 1; ((waited++))
    done
    if (( ok == 0 )); then
        log "FAILBACK ABORTED: old primary did not catch up in ${SYNC_TIMEOUT}s, standby stays the main db"
        unfreeze_standby
        return 1
    fi

    rsql "STOP REPLICA; RESET REPLICA ALL; SET PERSIST super_read_only=OFF; SET PERSIST read_only=OFF;" >>"$DETAIL_LOG" 2>&1
    if [[ "$(rsql 'SELECT @@read_only, @@super_read_only;' 2>/dev/null)" != $'0\t0' ]]; then
        log "ERROR: old primary did not become writable, check both servers before continuing"
        set_state MANUAL
        return 1
    fi
    local pfile ppos
    read -r pfile ppos < <(rsql "SHOW BINARY LOG STATUS" | awk '{print $1, $2}')
    detail "Old primary writable, coordinates $pfile / $ppos"

    lsql "STOP REPLICA; RESET REPLICA ALL;" >>"$DETAIL_LOG" 2>&1
    lsql "CHANGE REPLICATION SOURCE TO SOURCE_HOST='$PRIMARY_HOST', SOURCE_PORT=$PRIMARY_PORT,
          SOURCE_USER='$REPL_USER', SOURCE_PASSWORD='$REPL_PASS',
          SOURCE_LOG_FILE='$pfile', SOURCE_LOG_POS=$ppos, GET_SOURCE_PUBLIC_KEY=1;
          START REPLICA;" >>"$DETAIL_LOG" 2>&1
    sleep 3
    if [[ "$(lfield Replica_IO_Running)" != "Yes" || "$(lfield Replica_SQL_Running)" != "Yes" ]]; then
        log "WARNING: standby replication is not running after failback, run: $0 status"
    fi

    set_db_host "$PRIMARY_HOST"
    set_state NORMAL
    log "FAILBACK DONE: original primary is the main db again"
}

monitor() {
    log "Monitor started (state $(get_state))"
    local fails=0 oks=0 tick=0 tries=0
    while true; do
        ((tick++))
        case "$(get_state)" in
            NORMAL)
                if primary_alive; then
                    (( fails > 0 )) && log "Primary is responding again"
                    fails=0
                else
                    ((fails++)); log "Primary not responding ($fails/$FAIL_THRESHOLD)"
                    if (( fails >= FAIL_THRESHOLD )); then
                        if [[ "$(lfield Replica_IO_Running)" == "Yes" ]]; then
                            log "Standby is still connected to the primary, so it is not really down. Not promoting."
                            fails=0
                        elif [[ "$AUTO_PROMOTE" == "yes" ]]; then
                            promote_standby; fails=0; oks=0; tries=0
                        else
                            log "Primary is down. AUTO_PROMOTE is off, run: sudo $0 promote"; exit 2
                        fi
                    fi
                fi ;;
            FAILED_OVER)
                if primary_alive; then
                    ((oks++))
                    (( oks == 1 )) && fence_old_primary
                    if (( oks >= RECOVER_THRESHOLD )); then
                        if (( tries >= MAX_RESYNC_TRIES )); then
                            log "Resync failed $tries times, needs manual attention (see $DETAIL_LOG)"; set_state MANUAL
                        else
                            ((tries++)); resync_old_primary || sleep 30
                        fi
                        oks=0
                    fi
                else
                    oks=0
                fi ;;
            SYNCING)
                if ! primary_alive; then
                    log "Old primary went down again during sync"; set_state FAILED_OVER; oks=0
                elif [[ "$(rfield Replica_IO_Running)" == "No" || "$(rfield Replica_SQL_Running)" == "No" ]]; then
                    log "Old primary stopped replicating, rebuilding it"
                    detail "IO error: $(rfield Last_IO_Error) | SQL error: $(rfield Last_SQL_Error)"
                    set_state FAILED_OVER; oks=0
                elif check_sync; then
                    if [[ "$AUTO_FAILBACK" == "yes" ]]; then
                        failback || sleep 30
                    elif (( tick % 12 == 1 )); then
                        log "Old primary is caught up, run: sudo $0 failback"
                    fi
                elif (( tick % 12 == 1 )); then
                    log "Old primary is catching up (lag $(rfield Seconds_Behind_Source)s)"
                fi ;;
            MANUAL)
                log "State is MANUAL. Fix the problem, then run: sudo $0 reset"; exit 3 ;;
            *)
                log "Unknown state $(get_state)"; exit 4 ;;
        esac
        sleep "$CHECK_INTERVAL"
    done
}

status() {
    echo "State: $(get_state)"
    if primary_alive; then echo "Primary $PRIMARY_HOST: UP"; else echo "Primary $PRIMARY_HOST: DOWN"; fi
    echo "Standby read_only/super_read_only: $(lsql 'SELECT @@read_only, @@super_read_only;')"
    echo "--- standby replication:"
    lraw "SHOW REPLICA STATUS\G" 2>/dev/null | grep -E "Source_Host|Replica_IO_Running:|Replica_SQL_Running:|Seconds_Behind|Last_.*Error:" || echo "(none configured)"
    if primary_alive && rsql "SELECT 1;" >/dev/null 2>&1; then
        echo "--- primary replication:"
        rraw "SHOW REPLICA STATUS\G" 2>/dev/null | grep -E "Source_Host|Replica_IO_Running:|Replica_SQL_Running:|Seconds_Behind|Last_.*Error:" || echo "(none configured)"
        echo "Primary read_only/super_read_only: $(rsql 'SELECT @@read_only, @@super_read_only;')"
    fi
}

case "${1:-monitor}" in
    monitor)  monitor ;;
    status)   status ;;
    promote)
        primary_alive && echo "WARNING: the primary is still answering. Promoting now risks split-brain."
        read -r -p "Type PROMOTE to continue: " a; [[ "$a" == "PROMOTE" ]] && promote_standby || echo Cancelled ;;
    resync)   resync_old_primary ;;
    failback) failback ;;
    reset)    set_state NORMAL ;;
    *) echo "Usage: $0 [monitor|status|promote|resync|failback|reset]"; exit 1 ;;
esac
