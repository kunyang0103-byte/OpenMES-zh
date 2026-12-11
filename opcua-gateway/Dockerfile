FROM node:22-alpine

WORKDIR /app
COPY package.json ./
RUN npm install --omit=dev

COPY index.js ./
RUN mkdir -p /data
ENV OUTBOX_FILE=/data/opcua-outbox.jsonl
VOLUME ["/data"]
STOPSIGNAL SIGTERM

CMD ["node", "index.js"]
