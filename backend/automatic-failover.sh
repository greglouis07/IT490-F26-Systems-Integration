#!/bin/bash

set -uo pipefail

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$DIR/automatic-failover.conf"
mkdir -p "$WORK_DIR"

log() { echo "$(date '+%F %T') $*" | tee -a "$LOG_FILE"; }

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
set_state() { echo "$1" > "$STATE_FILE"; log "STATE -> $1"; }

app_dbs() {
    lsql "SHOW DATABASES" | grep -Ev '^(information_schema|mysql|performance_schema|sys)$'
}

set_db_host() {
    local ip="$1"
    cp -p "$INI_FILE" "$INI_FILE.pre-switch.bak" 2>>"$LOG_FILE"
    sed -i -E "s/^(\s*DB_HOST\s*=\s*).*/\1\"$ip\"/" "$INI_FILE"
    grep -n '^DB_HOST' "$INI_FILE" | tee -a "$LOG_FILE"
    if systemctl restart "$APP_SERVICE" 2>>"$LOG_FILE"; then
        log "DB_HOST -> $ip and $APP_SERVICE restarted"
    else
        log "WARNING: could not restart $APP_SERVICE on this machine. Restart the app wherever it runs."
    fi
}

promote_standby() {
    log "=== FAILOVER STARTED ==="
    if [[ "$FENCE_VIA_SSH" == "yes" ]]; then
        ssh -o BatchMode=yes -o ConnectTimeout=5 "$PRIMARY_SSH_USER@$PRIMARY_HOST" \
            "sudo -n systemctl stop mysql" >>"$LOG_FILE" 2>&1 \
            && log "Fence: stopped MySQL on old primary" || log "Fence: SSH fence did not work (host likely down)"
    fi

    log "Replication state before promotion:"
    lraw "SHOW REPLICA STATUS\G" 2>&1 \
        | grep -E "Source_Log_File|Read_Source_Log_Pos|Exec_Source_Log_Pos|Replica_IO_Running|Replica_SQL_Running|Last_.*Error" \
        | tee -a "$LOG_FILE"

    lsql "STOP REPLICA IO_THREAD;" 2>>"$LOG_FILE"
    local waited=0
    while (( waited < APPLY_TIMEOUT )); do
        [[ "$(lfield Replica_SQL_Running_State)" == *"has read all relay log"* ]] && { log "Relay log fully applied"; break; }
        sleep 1; ((waited++))
    done
    (( waited >= APPLY_TIMEOUT )) && log "WARNING: relay log not fully applied after ${APPLY_TIMEOUT}s, continuing"

    lsql "STOP REPLICA; RESET REPLICA ALL; SET PERSIST super_read_only=OFF; SET PERSIST read_only=OFF;" 2>>"$LOG_FILE"

    if [[ "$(lsql 'SELECT @@read_only, @@super_read_only;')" != $'0\t0' ]]; then
        log "ERROR: standby is still read-only after promotion. Needs manual attention."
        set_state MANUAL
        return 1
    fi
    log "Standby is writable (read_only=0, super_read_only=0)"
    set_state FAILED_OVER
    set_db_host "$STANDBY_HOST"
    log "=== FAILOVER COMPLETE. Standby is the main db. ==="
}

fence_old_primary() {
    rsql "SET PERSIST read_only=ON;" >>"$LOG_FILE" 2>&1 \
        && log "Old primary fenced (read_only=ON)" || log "WARNING: could not fence old primary"
}

resync_old_primary() {
    log "=== RESYNC STARTED: rebuilding old primary as a replica of the standby ==="
    if ! rsql "SELECT 1;" >/dev/null 2>&1; then
        log "ERROR: admin login to old primary failed (check ADMIN_USER/ADMIN_PASS and the account's host)"
        return 1
    fi
    fence_old_primary

    local ts; ts="$(date +%Y%m%d-%H%M%S)"
    local backup="$WORK_DIR/old-primary-before-resync-$ts.sql"
    local dump="$WORK_DIR/standby-snapshot-$ts.sql"

    log "Backing up old primary (anything it has that the standby lacks is kept only here): $backup"
    if ! MYSQL_PWD="$ADMIN_PASS" mysqldump -h "$PRIMARY_HOST" -P "$PRIMARY_PORT" -u "$ADMIN_USER" \
            --all-databases --single-transaction --routines --events --triggers > "$backup" 2>>"$LOG_FILE"; then
        log "ERROR: backup of old primary failed. Not touching it."
        return 1
    fi

    local dbs; dbs="$(app_dbs | tr '\n' ' ')"
    log "Dumping from standby: $dbs"
    if ! mysqldump --single-transaction --source-data=2 --routines --events --triggers \
            --databases $dbs > "$dump" 2>>"$LOG_FILE"; then
        log "ERROR: dump from standby failed."
        return 1
    fi

    local line file pos
    line="$(grep -m1 'CHANGE REPLICATION SOURCE' "$dump")"
    file="$(sed -E "s/.*SOURCE_LOG_FILE='([^']+)'.*/\1/" <<<"$line")"
    pos="$(sed -E "s/.*SOURCE_LOG_POS=([0-9]+).*/\1/" <<<"$line")"
    if [[ -z "$file" || -z "$pos" || "$file" == "$line" ]]; then
        log "ERROR: could not read binlog coordinates from dump"
        return 1
    fi
    log "Snapshot coordinates on standby: $file / $pos"

    rsql "STOP REPLICA; RESET REPLICA ALL;" >>"$LOG_FILE" 2>&1
    for db in $dbs; do rsql "DROP DATABASE IF EXISTS \`$db\`;" >>"$LOG_FILE" 2>&1; done
    if ! MYSQL_PWD="$ADMIN_PASS" mysql -h "$PRIMARY_HOST" -P "$PRIMARY_PORT" -u "$ADMIN_USER" < "$dump" 2>>"$LOG_FILE"; then
        log "ERROR: loading snapshot onto old primary failed."
        return 1
    fi

    if ! rsql "CHANGE REPLICATION SOURCE TO SOURCE_HOST='$STANDBY_HOST', SOURCE_PORT=3306,
               SOURCE_USER='$REPL_USER', SOURCE_PASSWORD='$REPL_PASS',
               SOURCE_LOG_FILE='$file', SOURCE_LOG_POS=$pos, GET_SOURCE_PUBLIC_KEY=1;
               START REPLICA;" >>"$LOG_FILE" 2>&1; then
        log "ERROR: could not start replication on old primary (does $REPL_USER@$PRIMARY_HOST exist on the standby?)"
        return 1
    fi
    rsql "SET PERSIST super_read_only=ON; SET PERSIST read_only=ON;" >>"$LOG_FILE" 2>&1

    sleep 3
    log "Old primary replica state: IO=$(rfield Replica_IO_Running) SQL=$(rfield Replica_SQL_Running) lag=$(rfield Seconds_Behind_Source)"
    set_state SYNCING
}

check_sync() {
    [[ "$(rfield Replica_IO_Running)" == "Yes" && "$(rfield Replica_SQL_Running)" == "Yes" \
       && "$(rfield Seconds_Behind_Source)" == "0" ]]
}

unfreeze_standby() { lsql "SET PERSIST super_read_only=OFF; SET PERSIST read_only=OFF;" >>"$LOG_FILE" 2>&1; }

failback() {
    if [[ "$(get_state)" != "SYNCING" ]]; then log "failback needs state SYNCING (state is $(get_state))"; return 1; fi
    if ! check_sync; then log "Old primary is not caught up yet, not switching"; return 1; fi

    log "=== FAILBACK STARTED ==="
    lsql "SET PERSIST super_read_only=ON; SET PERSIST read_only=ON;" >>"$LOG_FILE" 2>&1
    local file pos
    read -r file pos < <(lsql "SHOW BINARY LOG STATUS" | awk '{print $1, $2}')
    log "Standby frozen at $file / $pos. Waiting for old primary to reach exactly that point."

    local waited=0 ok=0
    while (( waited < SYNC_TIMEOUT )); do
        if [[ "$(rfield Relay_Source_Log_File)" == "$file" && "$(rfield Exec_Source_Log_Pos)" == "$pos" \
              && "$(rfield Replica_SQL_Running_State)" == *"has read all relay log"* ]]; then ok=1; break; fi
        sleep 1; ((waited++))
    done
    if (( ok == 0 )); then
        log "Old primary did not catch up within ${SYNC_TIMEOUT}s. Aborting, standby stays the main db."
        unfreeze_standby
        return 1
    fi
    log "Old primary is exactly caught up"

    rsql "STOP REPLICA; RESET REPLICA ALL; SET PERSIST super_read_only=OFF; SET PERSIST read_only=OFF;" >>"$LOG_FILE" 2>&1
    if [[ "$(rsql 'SELECT @@read_only, @@super_read_only;' 2>/dev/null)" != $'0\t0' ]]; then
        log "ERROR: old primary did not become writable. MANUAL ATTENTION: check both servers before continuing."
        set_state MANUAL
        return 1
    fi
    local pfile ppos
    read -r pfile ppos < <(rsql "SHOW BINARY LOG STATUS" | awk '{print $1, $2}')
    log "Old primary is writable again, coordinates $pfile / $ppos"

    lsql "STOP REPLICA; RESET REPLICA ALL;" >>"$LOG_FILE" 2>&1
    lsql "CHANGE REPLICATION SOURCE TO SOURCE_HOST='$PRIMARY_HOST', SOURCE_PORT=$PRIMARY_PORT,
          SOURCE_USER='$REPL_USER', SOURCE_PASSWORD='$REPL_PASS',
          SOURCE_LOG_FILE='$pfile', SOURCE_LOG_POS=$ppos, GET_SOURCE_PUBLIC_KEY=1;
          START REPLICA;" >>"$LOG_FILE" 2>&1
    sleep 3
    if [[ "$(lfield Replica_IO_Running)" != "Yes" || "$(lfield Replica_SQL_Running)" != "Yes" ]]; then
        log "WARNING: standby replication is not running after failback. Check: SHOW REPLICA STATUS\\G"
    fi

    set_db_host "$PRIMARY_HOST"
    set_state NORMAL
    log "=== FAILBACK COMPLETE. Original primary is the main db again. ==="
}

monitor() {
    log "Monitor started. State=$(get_state) primary=$PRIMARY_HOST AUTO_PROMOTE=$AUTO_PROMOTE AUTO_FAILBACK=$AUTO_FAILBACK"
    local fails=0 oks=0 tick=0 tries=0
    while true; do
        ((tick++))
        case "$(get_state)" in
            NORMAL)
                if primary_alive; then
                    (( fails > 0 )) && log "Primary responded again after $fails failed checks"
                    fails=0
                else
                    ((fails++)); log "Primary check failed ($fails/$FAIL_THRESHOLD)"
                    if (( fails >= FAIL_THRESHOLD )); then
                        if [[ "$(lfield Replica_IO_Running)" == "Yes" ]]; then
                            log "Replica IO thread still connected, so the primary is not really down. Not promoting."
                            fails=0
                        elif [[ "$AUTO_PROMOTE" == "yes" ]]; then
                            promote_standby; fails=0; oks=0; tries=0
                        else
                            log "AUTO_PROMOTE=no. Run: sudo $0 promote"; exit 2
                        fi
                    fi
                fi ;;
            FAILED_OVER)
                if primary_alive; then
                    ((oks++))
                    (( oks == 1 )) && { log "Old primary answers again. Locking it read-only and waiting for it to stay up."; fence_old_primary; }
                    if (( oks >= RECOVER_THRESHOLD )); then
                        if (( tries >= MAX_RESYNC_TRIES )); then
                            log "Resync failed $tries times. MANUAL ATTENTION needed."; set_state MANUAL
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
                    log "Old primary went down again during sync."; set_state FAILED_OVER; oks=0
                elif [[ "$(rfield Replica_IO_Running)" == "No" || "$(rfield Replica_SQL_Running)" == "No" ]]; then
                    log "Old primary replication stopped: $(rfield Last_IO_Error) $(rfield Last_SQL_Error). Will rebuild it."
                    set_state FAILED_OVER; oks=0
                elif check_sync; then
                    if [[ "$AUTO_FAILBACK" == "yes" ]]; then
                        failback || sleep 30
                    elif (( tick % 12 == 1 )); then
                        log "Old primary is caught up. Run: sudo $0 failback"
                    fi
                elif (( tick % 12 == 1 )); then
                    log "Waiting for old primary to catch up (lag=$(rfield Seconds_Behind_Source))"
                fi ;;
            MANUAL)
                log "State is MANUAL. Fix things by hand, then run: sudo $0 reset"; exit 3 ;;
            *)
                log "Unknown state $(get_state)"; exit 4 ;;
        esac
        sleep "$CHECK_INTERVAL"
    done
}

status() {
    echo "State:   $(get_state)"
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
