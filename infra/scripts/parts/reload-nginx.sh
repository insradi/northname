# Part of the scripts that change nginx, where a line "#@include infra/scripts/parts/reload-nginx.sh" stands for it.
#
# reload_nginx: has nginx take its new configuration, and sees to it that it did. `nginx -t` doesn't know what a running
# nginx refuses to change, such as what a limit counts visitors by: the reload then does nothing, `systemctl` calls it a
# success, and only nginx's own log knows better. So it looks for new workers, and starts nginx anew when none come.
reload_nginx() {
  local main old one
  main=$(cat /run/nginx.pid 2>/dev/null || true)
  old=" $(cat "/proc/$main/task/$main/children" 2>/dev/null || true) "
  systemctl reload-or-restart nginx
  for _ in $(seq 1 20); do
    # Another main process: it was started just now, with what the files say.
    if [ "$(cat /run/nginx.pid 2>/dev/null || true)" != "$main" ]; then return 0; fi
    for one in $(cat "/proc/$main/task/$main/children" 2>/dev/null || true); do
      case "$old" in *" $one "*) ;; *) return 0 ;; esac
    done
    sleep 0.25
  done
  echo "nginx kept its old configuration, so it starts anew: $(tail -n 1 /var/log/nginx/error.log 2>/dev/null || true)"
  systemctl restart nginx
}
