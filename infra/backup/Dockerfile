# Используем тот же образ PostgreSQL с исправленным gosu, что и основные БД.
# Compose передаёт именованный контекст postgres-base и собирает его первым.
ARG POSTGRES_IMAGE=platform-postgres:local
FROM ${POSTGRES_IMAGE}

RUN apt-get -o Acquire::Retries=0 -o Acquire::http::No-Cache=true update \
    && apt-get -o Acquire::Retries=0 -o Acquire::http::No-Cache=true install -y --no-install-recommends jq \
    && rm -rf /var/lib/apt/lists/*
COPY backup.sh /opt/backup/backup.sh
COPY deployment.sh /opt/backup/deployment.sh
RUN chmod 0755 /opt/backup/backup.sh
ENTRYPOINT ["bash", "/opt/backup/backup.sh"]
CMD ["loop"]
