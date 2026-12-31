FROM php:8.4-cli
RUN apt-get update && apt-get install -y --no-install-recommends unzip libicu-dev libpng-dev libjpeg-dev libfreetype-dev \
    && docker-php-ext-configure gd --with-jpeg --with-freetype \
    && docker-php-ext-install -j3 pdo_mysql pcntl bcmath intl gd \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
ENV HOME=/tmp
WORKDIR /app
