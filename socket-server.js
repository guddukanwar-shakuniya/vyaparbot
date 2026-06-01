/**
 * VyaparBot Socket Server
 *
 * Port 6111 — WebSocket server (frontend connects here via socket.io-client)
 * Port 6112 — HTTP server  (Laravel backend POSTs /emit-event here)
 *
 * Start: node socket-server.js
 */

const express = require('express');
const http = require('http');
const { Server } = require('socket.io');

// ---------------------------------------------------------------------------
// 1. WebSocket server on port 6111
// ---------------------------------------------------------------------------
const wsApp = express();
const wsServer = http.createServer(wsApp);

const io = new Server(wsServer, {
    cors: {
        origin: '*', // allow any origin — tighten in production
        methods: ['GET', 'POST'],
    },
});

io.on('connection', (socket) => {
    console.log(`[Socket] Client connected: ${socket.id}`);

    // Frontend: socket.emit('joinRoom', 'chat.{contact_id}')
    socket.on('joinRoom', (room) => {
        socket.join(room);
        console.log(`[Socket] ${socket.id} joined room: ${room}`);
    });

    // Frontend: socket.emit('leaveRoom', 'chat.{contact_id}')
    socket.on('leaveRoom', (room) => {
        socket.leave(room);
        console.log(`[Socket] ${socket.id} left room: ${room}`);
    });

    socket.on('disconnect', (reason) => {
        console.log(`[Socket] Client disconnected: ${socket.id} — ${reason}`);
    });
});

wsServer.listen(6111, () => {
    console.log('[Socket] WebSocket server running on port 6111');
});

// ---------------------------------------------------------------------------
// 2. HTTP server on port 6112 — receives POST /emit-event from Laravel
// ---------------------------------------------------------------------------
const apiApp = express();
apiApp.use(express.json());

apiApp.post('/emit-event', (req, res) => {
    const { channel, event, data } = req.body;

    if (!channel || !event) {
        console.warn('[HTTP] /emit-event: missing channel or event', req.body);
        return res.status(400).json({ error: 'channel and event are required' });
    }

    // Emit the event to all sockets in the given room (channel)
    io.to(channel).emit(event, data);

    console.log(`[HTTP] Emitted "${event}" to room "${channel}"`, JSON.stringify(data).slice(0, 200));
    res.json({ success: true, channel, event });
});

// Health-check
apiApp.get('/health', (_req, res) => res.json({ status: 'ok' }));

apiApp.listen(6112, '127.0.0.1', () => {
    console.log('[HTTP]   Internal HTTP server running on port 6112');
});