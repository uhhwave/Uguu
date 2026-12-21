FROM alpine:3.24

ENV PHP_V=83 \
    APP_DIR=/app \
    DIST_DIR=/app/dist \
    FILES_DIR=/var/www/files \
    DB_DIR=/var/www/db \
    NGINX_USER=nginx

RUN apk add --no-cache \
    bash curl git ca-certificates unzip tar make findutils coreutils \
    pngquant jq sqlite \
    nginx \
    php${PHP_V} php${PHP_V}-fpm php${PHP_V}-opcache php${PHP_V}-session \
    php${PHP_V}-ctype php${PHP_V}-fileinfo php${PHP_V}-curl php${PHP_V}-mbstring \
    php${PHP_V}-pdo php${PHP_V}-pdo_sqlite php${PHP_V}-sqlite3 \
    php${PHP_V}-zip php${PHP_V}-phar php${PHP_V}-openssl \
    php${PHP_V}-dom php${PHP_V}-xml php${PHP_V}-tokenizer \
    php${PHP_V}-pecl-apcu \
    composer \
  && update-ca-certificates

RUN ln -sf /usr/bin/php${PHP_V} /usr/bin/php \
 && ln -sf /usr/sbin/php-fpm${PHP_V} /usr/sbin/php-fpm

WORKDIR ${APP_DIR}
COPY . ${APP_DIR}
COPY uguu-font-assets/ /tmp/uguu-font-assets/

# Bun compiles the frontend assets (Linux/musl build).
RUN curl -fsSL https://bun.sh/install | bash \
 && ln -sf /root/.bun/bin/bun /usr/local/bin/bun

# Production build: compile templates/assets, then install without dev tooling.
# --ignore-scripts avoids native postinstall scripts that do not build on musl.
#
# BUILD_ID is stamped into the asset URLs so that browsers and Cloudflare
# may not keep serving JS/CSS/font stylesheets from an older build.
ARG BUILD_ID=dev
RUN bun install --ignore-scripts \
 && make build-prod \
 && sed -i "s|uguu\.min\.js|uguu.min.js?v=${BUILD_ID}|g; s|uguu\.min\.css|uguu.min.css?v=${BUILD_ID}|g; s|fonts\.css|fonts.css?v=${BUILD_ID}|g" build/html/min/*.html \
 && make install \
 && cp ${DIST_DIR}/delete.php ${DIST_DIR}/public/delete.php \
 && cp ${DIST_DIR}/admin.php ${DIST_DIR}/public/admin.php \
 && cp ${DIST_DIR}/missing.php ${DIST_DIR}/public/missing.php \
 && cp ${DIST_DIR}/paste.php ${DIST_DIR}/public/paste.php \
 && cp /tmp/uguu-font-assets/fonts.css ${DIST_DIR}/public/fonts.css \
 && mkdir -p ${DIST_DIR}/public/fonts \
 && cp /tmp/uguu-font-assets/fonts/* ${DIST_DIR}/public/fonts/ \
 && sed -i "s|/fonts\\.css|/fonts.css?v=${BUILD_ID}|g" ${DIST_DIR}/public/admin.php ${DIST_DIR}/public/delete.php \
 && sed -i "s|__BUILD_ID__|${BUILD_ID}|g" ${DIST_DIR}/public/paste.php \
 && rm -rf /tmp/uguu-font-assets ${APP_DIR}/uguu-font-assets ${APP_DIR}/build ${APP_DIR}/node_modules

# Random catboy mascot art, served from img/catboys (see CATBOYS in config).
COPY catboys/*.png /app/dist/public/img/catboys/

RUN mkdir -p ${FILES_DIR} ${DB_DIR} \
 && chown -R ${NGINX_USER}:${NGINX_USER} ${FILES_DIR} ${DB_DIR} ${DIST_DIR}

RUN mkdir -p /run/nginx /var/cache/nginx \
 && chown -R ${NGINX_USER}:${NGINX_USER} /run/nginx /var/cache/nginx

COPY docker/nginx.conf /etc/nginx/nginx.conf

# Alpine keeps the pool config in php-fpm.d and extra ini files in conf.d.
# A later file overrides the [www] pool from www.conf.
RUN printf "[www]\nuser = nginx\ngroup = nginx\nlisten = 127.0.0.1:9000\nclear_env = no\ncatch_workers_output = yes\npm = dynamic\npm.max_children = 10\npm.start_servers = 2\npm.min_spare_servers = 1\npm.max_spare_servers = 3\n" \
    > /etc/php${PHP_V}/php-fpm.d/zz-wavee.conf

RUN printf "upload_max_filesize=200M\npost_max_size=400M\nmemory_limit=512M\nmax_file_uploads=100\nexpose_php=Off\ndisplay_errors=Off\nlog_errors=On\ncgi.fix_pathinfo=0\nsession.cookie_httponly=1\nsession.cookie_samesite=Lax\nmax_execution_time=120\nmax_input_time=300\n; On the same filesystem as the file storage, so move_uploaded_file is a\n; rename instead of a cross-filesystem copy (the dir is created by the\n; entrypoint; the dotfile rule 404s it at the web server).\nupload_tmp_dir=/var/www/files/.tmp\n" \
    > /etc/php${PHP_V}/conf.d/99-uguu.ini

COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=5s --retries=5 CMD curl -fsS http://127.0.0.1:8080/ >/dev/null || exit 1

ENTRYPOINT ["/entrypoint.sh"]
