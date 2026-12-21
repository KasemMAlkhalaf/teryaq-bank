# Teryaq Bank API (Django). Build context: this folder.
# Web: gunicorn on :80 inside the Docker network (the outer Caddy does HTTPS).
# Worker: the same image with `python manage.py scheduler`.
FROM python:3.14-slim

ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 PIP_NO_CACHE_DIR=1 \
    APP_ENV=demo APP_DEBUG=false

WORKDIR /app
COPY requirements.txt .
RUN pip install -r requirements.txt

COPY . .
RUN rm -rf .venv storage && mkdir -p storage/app/private \
 && chown -R www-data:www-data storage \
 && chmod +x docker-entrypoint.sh

# www-data (uid 33), like the Laravel image: the KYC volume keeps its owner.
USER www-data
EXPOSE 80
ENTRYPOINT ["/app/docker-entrypoint.sh"]
CMD ["gunicorn", "config.wsgi", "--bind", "0.0.0.0:80", "--workers", "3", "--threads", "2", \
     "--timeout", "30", "--max-requests", "2000", "--max-requests-jitter", "200", \
     "--access-logfile", "-", "--forwarded-allow-ips", "*"]
