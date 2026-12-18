#!/usr/bin/env bash
#
# Перезапуск панели (artisan serve) и воркера очереди в screen-сессиях хоста.
# Запускать под тем же пользователем, что владеет сессиями: чужие сокеты screen (0700)
# недоступны, хотя в списке процессов чужая сессия видна.
#
# usage: restart-panel.sh [--force]
#
# --force — не ждать текущий деплой, погасить воркер сразу (деплой оборвётся и останется
# в running до DEPLOYER_STALE_AFTER).
#
# Окружение:
#   DEPLOYER_APP_DIR                  — каталог панели (по умолчанию родитель scripts/)
#   DEPLOYER_SERVER_SESSION           — имя screen-сессии сервера (deployer-server)
#   DEPLOYER_QUEUE_SESSION            — имя screen-сессии воркера (deployer-queue)
#   DEPLOYER_SERVE_HOST               — адрес artisan serve (0.0.0.0)
#   DEPLOYER_SERVE_PORT               — порт artisan serve (8888)
#   DEPLOYER_QUEUE_COMMAND            — команда воркера (php artisan queue:work --timeout=900)
#   DEPLOYER_QUEUE_RESTART_TIMEOUT    — сколько ждать текущий деплой, секунды (900)
#   DEPLOYER_SCREEN_START_CHECK_DELAY — пауза перед проверкой старта, секунды (1)

set -euo pipefail

APP_DIR="${DEPLOYER_APP_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
SERVER_SESSION="${DEPLOYER_SERVER_SESSION:-deployer-server}"
QUEUE_SESSION="${DEPLOYER_QUEUE_SESSION:-deployer-queue}"
SERVE_HOST="${DEPLOYER_SERVE_HOST:-0.0.0.0}"
SERVE_PORT="${DEPLOYER_SERVE_PORT:-8888}"
QUEUE_COMMAND="${DEPLOYER_QUEUE_COMMAND:-php artisan queue:work --timeout=900}"
QUEUE_RESTART_TIMEOUT="${DEPLOYER_QUEUE_RESTART_TIMEOUT:-900}"
START_CHECK_DELAY="${DEPLOYER_SCREEN_START_CHECK_DELAY:-1}"

force=0
for arg in "$@"; do
    case "$arg" in
        --force) force=1 ;;
        -h|--help) sed -n '3,21p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "Unknown option: $arg" >&2; exit 2 ;;
    esac
done

if ! command -v screen >/dev/null 2>&1; then
    echo "screen is not available on this host." >&2
    exit 1
fi

if [[ ! -f "$APP_DIR/artisan" ]]; then
    echo "artisan not found in $APP_DIR; set DEPLOYER_APP_DIR." >&2
    exit 1
fi

# Имя сессии ищем так же, как панель: screen перезапускает мастер с argv[0] = SCREEN,
# а ключ -S может приехать склеенным с другими флагами (-dmS name).
session_exists() {
    local output

    output=$(ps -o args= -C SCREEN 2>/dev/null) || true

    # Вывод копим заранее: при pipefail ранний exit awk рвёт pipe и ps получает SIGPIPE.
    awk -v name="$1" '
        {
            for (i = 1; i < NF; i++) {
                if ($i ~ /^-[A-Za-z]*S$/ && $(i + 1) == name) { found = 1 }
            }
        }
        END { exit !found }
    ' <<< "$output"
}

# login-оболочка, как у панели: профиль подтягивает PATH до нужного php.
login_run() {
    bash -lc "cd $(printf '%q' "$APP_DIR") && $1"
}

wait_gone() {
    local name="$1" timeout="$2" i
    for ((i = 0; i < timeout; i++)); do
        session_exists "$name" || return 0
        sleep 1
    done
    ! session_exists "$name"
}

stop_session() {
    local name="$1"
    session_exists "$name" || return 0

    screen -S "$name" -X quit || true
    if ! wait_gone "$name" 10; then
        echo "Screen session \"$name\" did not stop (run the script as the user owning it)." >&2
        return 1
    fi
}

start_session() {
    local name="$1" command="$2"

    screen -dmS "$name" bash -lc "cd $(printf '%q' "$APP_DIR") && $command"
    sleep "$START_CHECK_DELAY"

    if ! session_exists "$name"; then
        echo "Screen session \"$name\" failed to start: the command exited immediately." >&2
        return 1
    fi

    echo "Started screen session \"$name\"."
}

echo "Restarting queue worker in \"$QUEUE_SESSION\"..."
if session_exists "$QUEUE_SESSION"; then
    if (( force )); then
        stop_session "$QUEUE_SESSION"
    elif [[ "$(ps -eo args=)" == *"artisan queue:listen"* ]]; then
        # queue:listen запускает queue:work --once на каждую джобу и сигнал queue:restart не видит.
        stop_session "$QUEUE_SESSION"
    else
        login_run 'php artisan queue:restart'
        echo "Waiting up to ${QUEUE_RESTART_TIMEOUT}s for the current deploy to finish..."

        if ! wait_gone "$QUEUE_SESSION" "$QUEUE_RESTART_TIMEOUT"; then
            echo "Queue worker did not stop in ${QUEUE_RESTART_TIMEOUT}s; stopping it." >&2
            stop_session "$QUEUE_SESSION"
        fi
    fi
fi
start_session "$QUEUE_SESSION" "$QUEUE_COMMAND"

echo "Restarting server in \"$SERVER_SESSION\"..."
stop_session "$SERVER_SESSION"
start_session "$SERVER_SESSION" "php artisan serve --host=$SERVE_HOST --port=$SERVE_PORT"
