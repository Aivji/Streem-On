# StreamOverlay — PHP 8.2 + Apache image for Railway / any Docker host
FROM php:8.2-apache

# --- PHP extensions the app needs (PDO MySQL) + OPcache for speed ---
RUN docker-php-ext-install pdo_mysql \
 && docker-php-ext-enable opcache

# --- Apache: force exactly ONE MPM (mod_php needs prefork; some base images
#     ship mpm_event enabled too, which crashes with "More than one MPM loaded").
RUN a2dismod mpm_event mpm_worker 2>/dev/null || true; \
    a2enmod mpm_prefork rewrite headers expires deflate

# --- Tuned PHP + OPcache settings ---
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-streamoverlay.ini

# --- Virtual host (AllowOverride All so inc/ + lib/ .htaccess denies work) ---
COPY docker/vhost.conf /etc/apache2/sites-available/000-default.conf

# --- App code ---
WORKDIR /var/www/html
COPY . /var/www/html

# The one-time browser installer is not needed (boot migration handles it) and
# must never be publicly reachable.
RUN rm -f /var/www/html/install.php \
 && chown -R www-data:www-data /var/www/html

# Entrypoint waits for the DB, migrates, binds Apache to Railway's $PORT.
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 8080
ENTRYPOINT ["entrypoint.sh"]
CMD ["apache2-foreground"]
