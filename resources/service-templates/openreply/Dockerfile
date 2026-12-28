FROM node:20-slim AS build
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates curl && rm -rf /var/lib/apt/lists/*
WORKDIR /app
# Pin upstream so an upstream change cannot silently break the install.
RUN curl -fsSL https://codeload.github.com/diwennee/openreply/tar.gz/553bd17c48b1b58d145ad4091377ae1c38e4f320 | tar -xz --strip-components=1
RUN npm ci
# prisma generate and next build.
RUN npm run build

FROM node:20-slim
ENV NODE_ENV=production
# The cron service calls the app with wget.
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates wget && rm -rf /var/lib/apt/lists/*
WORKDIR /app
# The worker runs TypeScript through tsx, so it needs the sources and tsconfig.json, not only the build.
COPY --from=build /app/node_modules ./node_modules
COPY --from=build /app/.next ./.next
COPY --from=build /app/app/generated ./app/generated
COPY --from=build /app/public ./public
COPY --from=build /app/lib ./lib
COPY --from=build /app/worker ./worker
COPY --from=build /app/prisma ./prisma
COPY --from=build /app/scripts ./scripts
COPY --from=build /app/prisma.config.ts /app/next.config.ts /app/tsconfig.json /app/package.json /app/LICENSE ./
COPY env.sh /usr/local/bin/openreply-env
RUN chmod +x /usr/local/bin/openreply-env
EXPOSE 3000
ENTRYPOINT ["openreply-env"]
CMD ["npm", "run", "start"]
