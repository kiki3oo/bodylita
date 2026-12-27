FROM php:8.3-apache
RUN a2enmod headers remoteip deflate && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY apache.conf /etc/apache2/conf-enabled/bodylita.conf
COPY site/ /var/www/html/
COPY config.php render.php entrypoint.sh sync.sh /app/
RUN mv /var/www/html/index.html /app/index.template.html && chmod -R u=rwX,go=rX /var/www/html /app && chmod +x /app/*.sh
ENV BL_CONFIG=/app/config.php
VOLUME /data
EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s CMD curl -fs "http://127.0.0.1/order.php?stock" || exit 1
ENTRYPOINT ["/app/entrypoint.sh"]
