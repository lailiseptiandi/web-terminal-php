#!/usr/bin/env bash
# Run a command in a fresh Bash process with PHP CLI diagnostics on stderr.

case "${1:-help}" in
    run)
        if [[ $# -ne 2 ]]; then
            printf 'Usage: bash skill.sh run "command"\n' >&2
            exit 64
        fi
        php() {
            command php -d display_errors=0 -d log_errors=1 -d error_log= \
                -d error_reporting=-1 -d output_buffering=0 -d implicit_flush=1 "$@"
        }
        export -f php
        exec bash --noprofile --norc -c "$2" web-terminal
        ;;
    doctor)
        printf 'Bash %s\n' "$BASH_VERSION"
        for bin in php git composer node npm setsid; do
            printf '%-9s %s\n' "$bin" "$(command -v "$bin" || printf 'not found')"
        done
        if command -v php >/dev/null; then
            php -r 'printf("PHP %s | proc_open: %s\n", PHP_VERSION, function_exists("proc_open") ? "available" : "disabled");'
        fi
        ;;
    help|-h|--help)
        printf 'Usage: bash skill.sh doctor | run "command"\n'
        ;;
    *)
        printf 'Unknown action: %s\n' "$1" >&2
        exit 64
        ;;
esac
