# demo.pagapress.com: the public WordPress Playground demo (demo/README.md). Build context: the repository root.
# Built on the VPS by the infra repo's apps/pagapress/deploy.sh demo, which pushes it to the in-cluster registry.
# Stage 1 builds the release zip with bin/build-zip.sh itself; stage 2 serves it with the blueprint and the demo files.
FROM alpine:3.24 AS zip
RUN apk add --no-cache bash tar zip
WORKDIR /src
COPY . .
RUN bash bin/build-zip.sh && cp build/paga-*.zip /pagapress.zip

FROM nginxinc/nginx-unprivileged:1.29.8-alpine
ENV NGINX_ENTRYPOINT_QUIET_LOGS=1
COPY demo/nginx.conf /etc/nginx/conf.d/default.conf
COPY demo/index.html demo/demo.css demo/blueprint.json /usr/share/nginx/html/
COPY demo/pagapress-demo.php /usr/share/nginx/html/files/
COPY demo/products/*.jpg /usr/share/nginx/html/files/products/
COPY --from=zip /pagapress.zip /usr/share/nginx/html/pagapress.zip
USER root
RUN rm -f /usr/share/nginx/html/50x.html && nginx -t
USER 101
EXPOSE 8080
