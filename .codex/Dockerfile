ARG PHP_VERSION=8.3

FROM ghcr.io/kuaukutsu/agent-skills:codex-php${PHP_VERSION} AS build

# Arguments
ARG UID=10001
ARG WORKDIR="/src"

# Add user
RUN <<EOF
    getent group developer || addgroup -g ${UID} developer
    if ! getent passwd ${UID} >/dev/null; then
      adduser -u ${UID} -G developer -s /bin/sh -D developer;
    else
      existing_user=$(getent passwd 1000 | cut -d: -f1) &&
      addgroup ${existing_user} developer;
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

FROM redis:alpine AS redis-source

FROM build AS agent

# redis
COPY --from=redis-source /usr/local/bin/redis-cli /usr/local/bin/redis-cli

# extensions for debug and tests
RUN install-php-extensions pcov xdebug

# composer
COPY --from=composer:latest --link /usr/bin/composer /usr/bin/composer
RUN <<EOF
    mkdir /var/.composer
    chown developer /var/.composer
EOF
ENV COMPOSER_CACHE_DIR=/var/.composer

USER $UID
WORKDIR $WORKDIR

# herdr
RUN curl -fsSL https://releases.herdr.dev/app/install.sh | sh
ENV PATH="/home/developer/.local/bin:${PATH}"

RUN <<EOF
  git config --global user.name "Dmitriy Krivopalov"
  git config --global user.email "dimarik82@gmail.com"
EOF

ENTRYPOINT ["entrypoint.sh"]
CMD ["bash", "-l"]