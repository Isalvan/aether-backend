FROM postgres:15.10-alpine

# Instalar age para cifrado y descifrado de copias de seguridad
RUN apk add --no-cache age rclone ca-certificates

# Crear usuario y grupo no privilegiados con UID y GID 1000
RUN addgroup -g 1000 backup \
    && adduser -u 1000 -G backup -s /bin/sh -D backup

# Crear directorio /backups con permisos de escritura para el usuario backup
RUN mkdir -p /backups \
    && chown -R backup:backup /backups \
    && chmod 750 /backups

# Copiar scripts a /usr/local/bin con permisos de ejecución
COPY backup.sh restore.sh entrypoint.sh /usr/local/bin/
RUN chmod 755 /usr/local/bin/backup.sh /usr/local/bin/restore.sh /usr/local/bin/entrypoint.sh

# Establecer directorio de trabajo y usuario no privilegiado
WORKDIR /backups
USER backup

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
