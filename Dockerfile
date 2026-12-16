# Dockerfile tout-en-un pour Sekou sur Render (Frontend + Backend PHP + Apache)
FROM php:8.2-apache

# 1. Extensions PHP requises pour PostgreSQL, cURL (Gemini/Brevo) et mbstring
RUN apt-get update && apt-get install -y --no-install-recommends \
        libpq-dev \
        libcurl4-openssl-dev \
    && docker-php-ext-install pdo_pgsql curl mbstring \
    && rm -rf /var/lib/apt/lists/*

# 2. Modules Apache utiles
RUN a2enmod rewrite headers

# 3. Configuration PHP (support des uploads base64 jusqu'à 20 Mo + appels Gemini longs)
RUN { \
        echo "post_max_size = 32M"; \
        echo "upload_max_filesize = 25M"; \
        echo "memory_limit = 256M"; \
        echo "max_execution_time = 120"; \
        echo "session.save_path = \"/var/lib/php/sessions\""; \
    } > /usr/local/etc/php/conf.d/sekou.ini \
    && mkdir -p /var/lib/php/sessions /var/www/logs \
    && chown -R www-data:www-data /var/lib/php/sessions /var/www/logs

# 4. Copie du Frontend à la racine Web (/) et du Backend hors racine web (/var/www/backend -> /api)
COPY Frontend/ /var/www/html/
COPY Backend/ /var/www/backend/

# 5. Exposition sécurisée de /api et /health.php via Apache
RUN { \
        echo "Alias /api /var/www/backend"; \
        echo "Alias /health.php /var/www/backend/health.php"; \
        echo ""; \
        echo "<Directory /var/www/backend>"; \
        echo "    Options -Indexes"; \
        echo "    AllowOverride None"; \
        echo "    Require all granted"; \
        echo "    <FilesMatch \"^(config|bootstrap|mailer|init_db|rag|ai_core|file_tools)\\.php$|schema\\.sql$\">"; \
        echo "        Require all denied"; \
        echo "    </FilesMatch>"; \
        echo "</Directory>"; \
    } > /etc/apache2/conf-available/sekou.conf \
    && a2enconf sekou

EXPOSE 80

# 6. Adaptation au port dynamique $PORT de Render + initialisation idempotente du schéma SQL
CMD ["sh", "-c", "PORT_NUM=${PORT:-80}; sed -i \"s/Listen 80/Listen ${PORT_NUM}/g\" /etc/apache2/ports.conf && sed -i \"s/<VirtualHost \\*:80>/<VirtualHost *:${PORT_NUM}>/g\" /etc/apache2/sites-available/000-default.conf && php /var/www/backend/init_db.php && exec apache2-foreground"]
