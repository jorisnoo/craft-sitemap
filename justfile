# List available recipes
default:
    @just --list

# Install dependencies
install:
    composer install

# Update dependencies
update:
    composer update

# Fix code style
lint:
    vendor/bin/pint

# Check code style without fixing
lint-check:
    vendor/bin/pint --test

# Run tests
test:
    vendor/bin/pest

# Run all checks
check: lint-check test

# Run the checks GitHub runs, with the installed dependencies
verify: lint-check
    composer validate --no-check-publish
    composer audit
    vendor/bin/pest
    bash scripts/with-test-mysql.sh bash tests/integration/run.sh
