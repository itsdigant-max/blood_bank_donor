FROM php:8.2-apache

RUN docker-php-ext-install pdo pdo_mysql

COPY . /var/www/html/

RUN printf "display_errors = Off\nlog_errors = On\n" > /usr/local/etc/php/conf.d/production.ini \
    && printf "<Directory /var/www/html/config>\n    Require all denied\n</Directory>\n<Directory /var/www/html/database>\n    Require all denied\n</Directory>\n<Directory /var/www/html/includes>\n    Require all denied\n</Directory>\n" > /etc/apache2/conf-enabled/app-security.conf \
    && chown -R www-data:www-data /var/www/html

EXPOSE 80

CMD ["sh", "-c", "PORT_VAL=${PORT:-80}; sed -i \"s/^Listen .*/Listen ${PORT_VAL}/\" /etc/apache2/ports.conf && sed -i \"s/<VirtualHost \\*:[0-9]*>/<VirtualHost *:${PORT_VAL}>/\" /etc/apache2/sites-available/000-default.conf && exec apache2-foreground"]
