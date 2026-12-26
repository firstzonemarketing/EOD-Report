FROM node:22-alpine AS frontend
WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci

COPY app ./app
COPY components ./components
COPY lib ./lib
COPY scripts ./scripts
COPY next.config.mjs tsconfig.json tailwind.config.ts postcss.config.js next-env.d.ts ./

ARG NEXT_PUBLIC_API_BASE_URL=/api
ARG NEXT_PUBLIC_WEEK_START_DAY=1
ENV NEXT_PUBLIC_API_BASE_URL=${NEXT_PUBLIC_API_BASE_URL}
ENV NEXT_PUBLIC_WEEK_START_DAY=${NEXT_PUBLIC_WEEK_START_DAY}

RUN npm run build

FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
    libicu-dev \
    libonig-dev \
    libpq-dev \
    libzip-dev \
    unzip \
    && docker-php-ext-install pdo_mysql pdo_pgsql mbstring intl bcmath opcache zip \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY backend/ ./

RUN composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction \
    && rm -rf /root/.composer

COPY --from=frontend /app/out/ /var/www/html/public/
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/entrypoint.sh && chmod +x /usr/local/bin/entrypoint.sh

RUN printf "upload_max_filesize = 25M\npost_max_size = 27M\n" > /usr/local/etc/php/conf.d/portal-uploads.ini \
    && sed -i 's|/var/www/html|/var/www/html/public|g' /etc/apache2/sites-available/000-default.conf \
    && sed -i '/<Directory \/var\/www\/>/,/<\/Directory>/ s/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

EXPOSE 8080
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
