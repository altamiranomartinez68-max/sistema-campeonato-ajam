FROM php:8.2-apache

# Instalar extensiones PDO MySQL
RUN docker-php-ext-install pdo pdo_mysql

# Habilitar .htaccess y bloquear acceso directo a archivos sensibles
RUN a2enmod rewrite headers \
 && printf '<Directory /var/www/html>\n    Options -Indexes\n    AllowOverride All\n</Directory>\n' > /etc/apache2/conf-available/lidam-security.conf \
 && a2enconf lidam-security

# Ocultar errores de PHP al navegador en producción (se registran en logs)
RUN printf 'display_errors = Off\nlog_errors = On\nerror_reporting = E_ALL\n' > /usr/local/etc/php/conf.d/lidam-prod.ini

# Copiar los archivos del proyecto al servidor web
COPY . /var/www/html/

EXPOSE 80
