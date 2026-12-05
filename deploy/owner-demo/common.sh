#!/bin/sh
# Sourced by the three dedicated owner-demo launchers; never sources private env files.
set -eu

ecipoms_demo_fail() { printf '%s\n' "$*" >&2; exit 1; }
ecipoms_demo_identity() {
    case "$ecipoms_demo_name" in ''|*[!a-z0-9-]*|[!a-z]*|*-) ecipoms_demo_fail 'Use --name with lowercase letters, digits or hyphens; begin with a letter and end with a letter or digit.';; esac
    [ "${#ecipoms_demo_name}" -le 24 ] || ecipoms_demo_fail 'The demo name must have 24 characters or fewer.'
    ecipoms_demo_project=ec-ipoms-owner-demo
    [ "$ecipoms_demo_name" = default ] || ecipoms_demo_project="ec-ipoms-owner-demo-$ecipoms_demo_name"
    ecipoms_demo_parent="$ecipoms_demo_root/storage/owner-demo"
    ecipoms_demo_profile="$ecipoms_demo_parent/$ecipoms_demo_name"
    ecipoms_demo_image="$ecipoms_demo_project:local"
    for ecipoms_demo_path in "$ecipoms_demo_root/storage" "$ecipoms_demo_parent" "$ecipoms_demo_profile"; do
        [ ! -L "$ecipoms_demo_path" ] || ecipoms_demo_fail 'A demo path is a symbolic link. Refusing to use it.'
        [ ! -e "$ecipoms_demo_path" ] || [ -d "$ecipoms_demo_path" ] || ecipoms_demo_fail 'A demo directory path is already a file.'
    done
    case "$ecipoms_demo_root" in *,*|*'
'*) ecipoms_demo_fail 'The project folder path must not contain commas or line breaks.';; esac
}
ecipoms_demo_port_check() {
    case "$ecipoms_demo_port" in ''|0*|*[!0-9]*) ecipoms_demo_fail 'Use a localhost port between 1024 and 65535, without a leading zero.';; esac
    [ "${#ecipoms_demo_port}" -ge 4 ] && [ "${#ecipoms_demo_port}" -le 5 ] && [ "$ecipoms_demo_port" -ge 1024 ] && [ "$ecipoms_demo_port" -le 65535 ] || ecipoms_demo_fail 'Use a localhost port between 1024 and 65535.'
}
ecipoms_demo_docker() {
    command -v docker >/dev/null 2>&1 || ecipoms_demo_fail 'Install Docker Desktop and start it before running the owner demo.'
    docker info >/dev/null 2>&1 || ecipoms_demo_fail 'Docker Desktop is not ready. Start it and retry.'
    docker compose version >/dev/null 2>&1 || ecipoms_demo_fail 'Docker Compose v2 is required.'
}
ecipoms_demo_port_free() {
    ecipoms_demo_ports=$(docker ps --format '{{.Ports}}')
    if printf '%s\n' "$ecipoms_demo_ports" | awk -v port="$ecipoms_demo_port" 'index($0, ":" port "->") {found=1} END {exit !found}'; then
        ecipoms_demo_fail "Port $ecipoms_demo_port is already published by a container. Stop only the previous owner demo with stop-owner-demo.sh, or choose another --port."
    fi
    if command -v lsof >/dev/null 2>&1 && lsof -nP -iTCP:"$ecipoms_demo_port" -sTCP:LISTEN >/dev/null 2>&1; then
        ecipoms_demo_fail "Port $ecipoms_demo_port already has a listener. Choose another --port; no existing service was stopped."
    fi
}
ecipoms_demo_unused_resources() {
    [ -z "$(docker ps -aq --filter "label=com.docker.compose.project=$ecipoms_demo_project")" ] || ecipoms_demo_fail 'Containers already exist for this demo name. Preserve them; use start-owner-demo.sh or a new --name.'
    ecipoms_demo_volumes=$(docker volume ls --format '{{.Name}}')
    for ecipoms_demo_suffix in db runtime mail; do
        if printf '%s\n' "$ecipoms_demo_volumes" | awk -v name="$ecipoms_demo_project-$ecipoms_demo_suffix" '$0==name{found=1} END{exit !found}'; then
            ecipoms_demo_fail 'A volume already exists for this demo name. It will not be reused for first-owner setup; use a new --name.'
        fi
    done
    ecipoms_demo_networks=$(docker network ls --format '{{.Name}}')
    if printf '%s\n' "$ecipoms_demo_networks" | awk -v name="$ecipoms_demo_project-network" '$0==name{found=1} END{exit !found}'; then
        ecipoms_demo_fail 'A network already exists for this demo name. Preserve it and use a new --name.'
    fi
    if docker image inspect "$ecipoms_demo_image" >/dev/null 2>&1; then
        ecipoms_demo_fail 'An image already exists for this demo name. Preserve it and use a new --name.'
    fi
}
ecipoms_demo_compose() {
    (
        # The selected private file is authoritative, including when the caller has Compose variables set.
        unset COMPOSE_FILE COMPOSE_PROJECT_NAME COMPOSE_PROFILES COMPOSE_ENV_FILES COMPOSE_PATH_SEPARATOR
        unset ECIPOMS_OWNER_DEMO_PROJECT ECIPOMS_OWNER_DEMO_PORT ECIPOMS_OWNER_DEMO_PROFILE ECIPOMS_OWNER_DEMO_IMAGE ECIPOMS_OWNER_DEMO_DB_PASSWORD ECIPOMS_OWNER_DEMO_ROOT_PASSWORD
        docker compose -p "$ecipoms_demo_project" --env-file "$ecipoms_demo_profile/compose.env" -f "$ecipoms_demo_root/compose.owner-demo.yaml" "$@"
    )
}
ecipoms_demo_read_profile() {
    for ecipoms_demo_file in project profile.json app.env worker.env compose.env backup-owner.env; do
        [ -f "$ecipoms_demo_profile/$ecipoms_demo_file" ] && [ ! -L "$ecipoms_demo_profile/$ecipoms_demo_file" ] || ecipoms_demo_fail 'The selected private demo profile is missing or contains a symbolic link. No service was changed.'
    done
    [ "$(cat "$ecipoms_demo_profile/project")" = "$ecipoms_demo_project" ] || ecipoms_demo_fail 'The selected folder is not this owner-demo project.'
    # Validate every Compose value without executing it or allowing it to target another project.
    awk -F= -v project="$ecipoms_demo_project" -v profile="./storage/owner-demo/$ecipoms_demo_name" '
        NF!=2 || seen[$1]++ {bad=1; next}
        $1=="ECIPOMS_OWNER_DEMO_PROJECT" {if($2!=project)bad=1; n++; next}
        $1=="ECIPOMS_OWNER_DEMO_PORT" {if($2!~/^[0-9][0-9][0-9][0-9][0-9]?$/ || $2+0<1024 || $2+0>65535)bad=1; n++; next}
        $1=="ECIPOMS_OWNER_DEMO_PROFILE" {if($2!=profile)bad=1; n++; next}
        $1=="ECIPOMS_OWNER_DEMO_IMAGE" {if($2!=project ":local")bad=1; n++; next}
        $1=="ECIPOMS_OWNER_DEMO_DB_PASSWORD" || $1=="ECIPOMS_OWNER_DEMO_ROOT_PASSWORD" {if(length($2)!=64 || $2~/[^a-f0-9]/)bad=1; n++; next}
        {bad=1} END {exit bad || n!=6}
    ' "$ecipoms_demo_profile/compose.env" || ecipoms_demo_fail 'Demo Compose configuration changed or is invalid. No service was changed.'
    ecipoms_demo_port=$(awk -F= '$1=="ECIPOMS_OWNER_DEMO_PORT" {print $2}' "$ecipoms_demo_profile/compose.env")
    ecipoms_demo_port_check
}
ecipoms_demo_verify_image() {
    [ "$(docker image inspect --format '{{ index .Config.Labels "org.ecipoms.owner-demo" }}' "$ecipoms_demo_image")" = "$ecipoms_demo_project" ] || ecipoms_demo_fail 'The selected owner-demo image is missing or belongs to another project.'
}
ecipoms_demo_verify_config() {
    # Existing demo images may still contain the original CLI filename.
    docker run --rm --network none --user "$(id -u):$(id -g)" --entrypoint php \
        --mount "type=bind,source=$ecipoms_demo_profile,target=/profile,readonly" \
        "$ecipoms_demo_image" -r '
            $entry = $argv[1];
            if (!is_file($entry)) {
                $entry = "deploy/owner-demo/profile.php";
            }
            array_shift($argv);
            $argv[0] = $entry;
            require $entry;
        ' -- deploy/owner-demo/profile-cli.php verify --directory=/profile --name="$ecipoms_demo_name"
}
ecipoms_demo_owned_resources() {
    ecipoms_demo_db_label=$(docker volume inspect --format '{{ index .Labels "org.ecipoms.owner-demo" }}' "$ecipoms_demo_project-db" 2>/dev/null) || ecipoms_demo_fail 'The demo database volume is missing. Starting could create an empty replacement, so startup was refused. Preserve the profile and investigate locally.'
    [ "$ecipoms_demo_db_label" = "$ecipoms_demo_project" ] || ecipoms_demo_fail 'The database volume is not labeled for this owner demo. No service was changed.'
    for ecipoms_demo_suffix in runtime mail; do
        if ecipoms_demo_label=$(docker volume inspect --format '{{ index .Labels "org.ecipoms.owner-demo" }}' "$ecipoms_demo_project-$ecipoms_demo_suffix" 2>/dev/null); then
            [ "$ecipoms_demo_label" = "$ecipoms_demo_project" ] || ecipoms_demo_fail 'A demo runtime or mail volume belongs to a different project.'
        fi
    done
    ecipoms_demo_network_label=$(docker network inspect --format '{{ index .Labels "org.ecipoms.owner-demo" }}' "$ecipoms_demo_project-network" 2>/dev/null) || ecipoms_demo_fail 'The expected isolated demo network is missing. No service was changed.'
    [ "$ecipoms_demo_network_label" = "$ecipoms_demo_project" ] || ecipoms_demo_fail 'The selected network does not belong to this owner demo.'
}
