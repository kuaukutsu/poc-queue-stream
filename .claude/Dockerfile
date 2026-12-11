ARG PHP_VERSION=8.3

FROM ghcr.io/kuaukutsu/agent-skills:claude-php${PHP_VERSION} AS build

# Arguments
ARG UID=10001
ARG WORKDIR="/src"

# Add user
RUN <<EOF
    getent group www-data || addgroup -g ${UID} www-data
    if ! getent passwd ${UID} >/dev/null; then
      adduser -u ${UID} -G www-data -s /bin/sh -D developer;
    else
      existing_user=$(getent passwd 1000 | cut -d: -f1) &&
      addgroup ${existing_user} www-data;
    fi
EOF

FROM build AS cli

USER $UID
WORKDIR $WORKDIR

RUN <<EOF
  git config --global user.name "Dmitriy Krivopalov"
  git config --global user.email "dimarik82@gmail.com"
EOF

ENTRYPOINT ["entrypoint.sh"]
CMD ["bash", "-l"]
