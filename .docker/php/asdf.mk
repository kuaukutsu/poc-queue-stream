##@ PHP

php-set: _asdf_install ## php asdf install and set latest version
	asdf set php latest:$(PHP_VERSION)

_asdf_install:
	PKG_CONFIG_PATH="$$(brew --prefix openssl@3)/lib/pkgconfig" \
    PHP_CONFIGURE_OPTIONS="--with-openssl=$$(brew --prefix openssl@3) --with-iconv=$$(brew --prefix libiconv)" \
    asdf install php latest:$(PHP_VERSION)