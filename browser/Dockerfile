FROM mcr.microsoft.com/playwright:v1.66.0-noble
WORKDIR /srv
COPY package*.json ./
RUN npm ci --omit=dev
COPY server.js ./
USER pwuser
CMD ["node", "server.js"]
