#!/usr/bin/env bash
# Extract the MySQL templates from the adjacent Postfix guide.
set -euo pipefail
umask 077
guide=$(dirname "$0")/../POSTFIX_CONF.md

read -r -p 'Database host [localhost]: ' hosts
hosts=${hosts:-localhost}
read -r -p 'Database name: ' dbname
read -r -p 'Database user: ' user
IFS= read -rs -p 'Database password: ' password
printf '\n' >&2
if [[ -z $dbname || -z $user || -z $password ]]; then
    echo 'Database name, user and password are required.' >&2
    exit 1
fi

tmpdir=$(mktemp -d)
printf 'Map directory: %s\n' "$tmpdir"
heading='^### `(mysql_[a-z_]+\.cf)`$'
count=0
while IFS= read -r line; do
    [[ $line =~ $heading ]] || continue
    file=${BASH_REMATCH[1]}
    read -r line
    read -r line
    [[ $line == '```ini' ]] || exit 1
    while IFS= read -r line && [[ $line != '```' ]]; do
        case "$line" in
            'hosts = '*) line="hosts = $hosts" ;;
            'dbname = '*) line="dbname = $dbname" ;;
            'user = '*) line="user = $user" ;;
            'password = '*) line="password = $password" ;;
        esac
        printf '%s\n' "$line"
    done > "$tmpdir/$file"
    [[ $line == '```' ]] || exit 1
    ((count+=1))
done < "$guide"
[[ $count -eq 10 ]] || { echo "Expected 10 maps, found $count" >&2; exit 1; }
