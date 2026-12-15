# Image for the React + TypeScript web UI, served by Vite's dev server.

# Node 22 on Alpine Linux (a small base image).
FROM node:22-alpine

WORKDIR /app

# Copy only the package files first, then install. Docker caches each step,
# so the slow `npm ci` reruns only when dependencies change, not on every
# source edit. `npm ci` installs exactly what package-lock.json lists.
COPY package*.json ./
RUN npm ci
COPY . .

EXPOSE 5173
# docker-compose.yml bind-mounts ./frontend over /app, which hides the
# node_modules installed above, so install again at start-up, then run the
# dev server (see "dev" in package.json).
CMD ["sh", "-c", "npm install && npm run dev"]
