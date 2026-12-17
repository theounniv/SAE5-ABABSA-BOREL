FROM composer:2@sha256:5190d9b445add2fa26090108273cb1ef1e1af98175201c737b85b3c4f90fbf7c AS dependencies
WORKDIR /app
COPY composer.json composer.lock symfony.lock ./
RUN composer install --prefer-dist --no-interaction --no-progress --no-dev --no-scripts

FROM php:8.4-apache@sha256:db8dc42d99cf6e968d1c0279d5d06f3aa505841e0b20eca41ef91965d90dc60c
WORKDIR /app
RUN sed -i 's!/var/www/html!/app/public!g' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /app/public>\n    Require all granted\n    FallbackResource /index.php\n</Directory>\n' > /etc/apache2/conf-available/sae5.conf \
    && a2enconf sae5
COPY .env composer.json ./
COPY bin/ bin/
COPY config/ config/
COPY public/ public/
COPY src/ src/
COPY templates/ templates/
COPY --from=dependencies /app/vendor/ vendor/
RUN mkdir -p var/cache var/log var/passkeys && chown -R www-data:www-data var
