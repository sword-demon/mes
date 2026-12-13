FROM node:22-alpine AS build

ARG FRONTEND=web
WORKDIR /app

COPY frontend/${FRONTEND}/package.json frontend/${FRONTEND}/package-lock.json ./
RUN npm ci

COPY frontend/${FRONTEND}/ ./
RUN npm run build
RUN if [ "$FRONTEND" = "mobile" ]; then mv dist/build/h5 /site; else mv dist /site; fi

FROM nginx:stable-alpine

COPY docker/nginx/frontend.conf.template /etc/nginx/templates/default.conf.template
COPY --from=build /site /usr/share/nginx/html

EXPOSE 80
