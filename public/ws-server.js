const http = require('http');
const crypto = require('crypto');
const WebSocket = require('ws');
const express = require('express');
const cors = require('cors');

const app = express();

/**
 * Config por entorno:
 * - LOCAL: defaults a localhost / 127.0.0.1
 * - PROD: puedes setear WS_HOST/BRIDGE_HOST a 127.0.0.1 (si va detrás de Nginx),
 *         o 0.0.0.0 si necesitas escuchar en todas las interfaces.
 */
const WS_HOST     = process.env.WS_HOST     || '127.0.0.1';
const WS_PORT     = Number(process.env.WS_PORT || 3001);
const BRIDGE_HOST = process.env.BRIDGE_HOST || '127.0.0.1';
const BRIDGE_PORT = Number(process.env.BRIDGE_PORT || 3002);

// Obligatorio en producción: sin NOTIFY_TOKEN el bridge y la
// identificación WS fallan cerrados (503 / sin autorización).
const NOTIFY_TOKEN = process.env.NOTIFY_TOKEN || '';

// Detecta “producción” por NODE_ENV (recomendado)
const isProd = (process.env.NODE_ENV || '').toLowerCase() === 'production';

// --- WebSocket server ---
const server = http.createServer();
const wss = new WebSocket.Server({ server });

let clients = [];

wss.on('connection', function connection(ws, req) {
	ws.isAlive = true;
	ws.on('pong', () => (ws.isAlive = true));

	clients.push(ws);

	ws.on('close', () => {
		clients = clients.filter(c => c !== ws);
	});

	// ESCUCHAR MENSAJES ENTRANTES
	ws.on('message', raw => {
		let data;
		try {
			data = JSON.parse(raw.toString());
		} catch (e) {
			console.warn('❌ WS payload inválido');
			return;
		}

		if (!data || typeof data !== 'object' || Array.isArray(data)) return;
		// 🔐 IDENTIFICAR USUARIO
		if (data.type === 'identify') {
			const uid = Number(data.user_id);
			const scope = Number.isInteger(uid) && uid > 0 ? verifyWsToken(uid, data.ws_token) : null;
			if (!scope) { ws.userId = null; ws.aiSalesAuthorized = false; ws.aiSalesAuthExp = 0; return; }
			ws.userId = uid;
			ws.aiSalesAuthorized = scope === 'admin';
			ws.aiSalesAuthExp = Number(String(data.ws_token).split('.')[0]) * 1000;
			return;
		}

		// 💬 DIRECT MESSAGE
		if (data.type === 'direct_message') {
			const toUserId = Number(data.to_user_id);
			const fromUserId = ws.userId || null;

			if (!Number.isInteger(toUserId) || toUserId<=0 || !isAuthenticated(ws)) return;

			clients.forEach(client => {
				if (client.readyState === WebSocket.OPEN && isAuthenticated(client) && client.userId === toUserId) {
					client.send(JSON.stringify({
						type: 'direct_message',
						from_user_id: fromUserId,
						message: data.message,
						created_at: new Date().toISOString()
					}));
				}
			});
		}
	});
});

const AI_SALES_KINDS = ['draft_job', 'send'];
const AI_SALES_STATUSES = ['PENDING','PROCESSING','COMPLETED','FAILED','SENDING','SEND_UNCERTAIN','POST_SEND_PENDING','SENT','APPROVED'];
function isAuthenticated(client){return !!(client && client.userId && client.aiSalesAuthExp && client.aiSalesAuthExp >= Date.now());}
function verifyWsToken(userId, token) {
	if (!NOTIFY_TOKEN) return null; // fail closed
	if (!token || typeof token !== 'string') return null;
	const parts = token.split('.');
	if (parts.length !== 3) return null;
	const [exp, scope, sig] = parts;
	if (!['user','admin'].includes(scope) || !/^\d+$/.test(exp) || Number(exp) * 1000 < Date.now()) return null;
	const expected = crypto.createHmac('sha256', NOTIFY_TOKEN).update(userId + '.' + exp + '.' + scope).digest('hex');
	try { return crypto.timingSafeEqual(Buffer.from(sig), Buffer.from(expected)) ? scope : null; } catch (e) { return null; }
}
function validateNotifyPayload(body) {
	if (!body || typeof body !== 'object' || Array.isArray(body)) return null;
	if (body.type === 'force_logout') { const uid = Number(body.to_user_id ?? body.user_id); if (!Number.isInteger(uid) || uid <= 0) return null; return { type: 'force_logout', to_user_id: uid, message: typeof body.message === 'string' ? body.message : '' }; }
	if (body.type === 'ai_sales.operational_status') {
		const cid = Number(body.conversation_id);
		if (!Number.isInteger(cid) || cid <= 0) return null;
		if (!AI_SALES_KINDS.includes(body.kind)) return null;
		if (!AI_SALES_STATUSES.includes(body.status)) return null;
		const combos={draft_job:['PENDING','PROCESSING','COMPLETED','FAILED'],send:['SENDING','SEND_UNCERTAIN','POST_SEND_PENDING','SENT','APPROVED']};
		if(!combos[body.kind].includes(body.status)) return null;
		const out = { type: body.type, conversation_id: cid, kind: body.kind, status: body.status };
		if (body.message_id !== undefined) {
			const mid = Number(body.message_id);
			if (!Number.isInteger(mid) || mid <= 0) return null;
			out.message_id = mid;
		}
		return out;
	}
	if (body.type === 'ai_sales.new_inbound_message') {
		return { type: body.type, message: 'AI Sales inbox updated' };
	}
	// Private legacy events require explicit recipient; broadcast only via to_user_id='all'.
	// direct_message is always private: never broadcast to all recipients.
	if (body.type === 'direct_message' && (body.to_user_id === 'all' || Array.isArray(body.to_user_id))) return null;
	if (body.to_user_id === undefined || body.to_user_id === null || body.to_user_id === '') return null;
	if (body.to_user_id !== 'all' && !(Array.isArray(body.to_user_id) ? body.to_user_id.length && body.to_user_id.every(v=>Number.isInteger(Number(v))&&Number(v)>0) : Number.isInteger(Number(body.to_user_id)) && Number(body.to_user_id)>0)) return null;
	if (typeof body.message === 'string' && body.message) {
		// Legacy notification/message events: forward
		// only whitelisted fields, never arbitrary data.
		const out = { message: body.message };
		for (const k of ['type','to_user_id','chat_id','from_user_id','created_at','notification_type','title','recipient_id','recipients']) {
			if (body[k] !== undefined) out[k] = body[k];
		}
		if (typeof body.link==='string' && /^\/(?!\/)/.test(body.link)) out.link=body.link;
		if (body.notification_link !== undefined) out.notification_link = body.notification_link;
		if (body.to_user_id==='all') out.to_user_id='all';
		return out;
	}
	return null;
}
function broadcastNotification(payload) {
	const aiSales = typeof payload.type === 'string' && payload.type.startsWith('ai_sales.');
	clients.forEach(client => {
		if (client.readyState !== WebSocket.OPEN) return;
		if (aiSales && (!client.aiSalesAuthorized || !client.aiSalesAuthExp || client.aiSalesAuthExp < Date.now())) { client.aiSalesAuthorized=false; return; }
		if (!aiSales && !isAuthenticated(client)) return;
		if (!aiSales && payload.to_user_id && payload.to_user_id!=='all' && !(Array.isArray(payload.to_user_id)?payload.to_user_id.map(Number).includes(client.userId):client.userId===Number(payload.to_user_id))) return;
		client.send(JSON.stringify(payload));
	});
}

// heartbeat
const interval = setInterval(() => {
	clients.forEach(ws => {
		if (!ws.isAlive) return ws.terminate();
		ws.isAlive = false;
		ws.ping();
	});
}, 30000);

// --- HTTP bridge (PARA PHP) ---
if (!isProd) {
	// En local es cómodo permitir CORS
	app.use(cors());
}

app.use(express.json());

app.post('/notify', (req, res) => {
	// Seguridad: token simple (si existe NOTIFY_TOKEN)
	if (!NOTIFY_TOKEN) return res.status(503).json({success:false,message:'Notification authentication not configured.'});
	const provided = Buffer.from(req.get('X-Notify-Token') || '');
	const expected = Buffer.from(NOTIFY_TOKEN);
	if (provided.length !== expected.length || !crypto.timingSafeEqual(provided, expected)) {
		return res.status(401).json({ success: false, message: 'Unauthorized' });
	}

	const payload = validateNotifyPayload(req.body);
	if (!payload) {
		return res.status(400).json({ success: false, message: 'Invalid notification payload.' });
	}
	broadcastNotification(payload);
	res.json({ success: true });
});

app.get('/health', (req, res) => res.json({ ok: true }));

if (require.main === module) server.listen(WS_PORT, WS_HOST, () => {
	console.log(`🟢 WS listening on ws://${WS_HOST}:${WS_PORT} (${isProd ? 'PROD' : 'LOCAL'})`);
});

if (require.main === module) app.listen(BRIDGE_PORT, BRIDGE_HOST, () => {
	console.log(`🟢 Bridge listening on http://${BRIDGE_HOST}:${BRIDGE_PORT}/notify (${isProd ? 'PROD' : 'LOCAL'})`);
});
module.exports = { app, validateNotifyPayload, verifyWsToken, isAuthenticated, broadcastNotification, wss, server, clients: () => clients };
