# Use official PHP image with Apache
FROM php:8.2-apache

# Install dependencies required for curl and mbstring
RUN apt-get update && apt-get install -y \
    libcurl4-openssl-dev \
    libonig-dev \
    && rm -rf /var/lib/apt/lists/*

# Install the exact PHP extensions you listed
RUN docker-php-ext-install mysqli curl mbstring

# Enable Apache mod_rewrite (useful for routing)
RUN a2enmod rewrite

# Increase upload and POST limits to 50MB
RUN echo "upload_max_filesize = 50M\npost_max_size = 50M" > /usr/local/etc/php/conf.d/custom_uploads.ini

# Install system dependencies for image processing
RUN apt-get update && apt-get install -y \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev

# Configure and install the GD extension
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install gd

# Set the working directory
WORKDIR /var/www/html