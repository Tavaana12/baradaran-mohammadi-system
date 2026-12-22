/* Local-first storage foundation. No server or network dependency. */
(function (root) {
  'use strict';
  const DB_NAME = 'baradaran-mohammadi-local';
  const DB_VERSION = 1;
  const TABLES = ['users','customers','products','sales','sale_items','supplier_ledger','purchases','purchase_items','cash_transactions','customer_ledger','stock_movements'];
  const META = 'meta';
  const encoder = new TextEncoder();
  const decoder = new TextDecoder();
  let dbPromise;
  let unlockedAt = 0;
  let sessionExpiresAt = 0;
  const SESSION_KEY = 'bm-remembered-session';
  const SESSION_DURATION = 24 * 60 * 60 * 1000;

  function openDB() {
    if (dbPromise) return dbPromise;
    dbPromise = new Promise((resolve, reject) => {
      const request = indexedDB.open(DB_NAME, DB_VERSION);
      request.onupgradeneeded = () => {
        const db = request.result;
        for (const name of TABLES) {
          if (!db.objectStoreNames.contains(name)) db.createObjectStore(name, { keyPath: 'id', autoIncrement: true });
        }
        if (!db.objectStoreNames.contains(META)) db.createObjectStore(META, { keyPath: 'key' });
      };
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => { dbPromise = null; reject(request.error); };
      request.onblocked = () => reject(new Error('پایگاه داده در دستگاه دیگری باز است؛ صفحه‌های دیگر را ببندید.'));
    });
    return dbPromise;
  }

  function requestResult(request) {
    return new Promise((resolve, reject) => {
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    });
  }

  async function transaction(names, mode, work) {
    const db = await openDB();
    return new Promise((resolve, reject) => {
      const tx = db.transaction(names, mode);
      let result;
      try { result = work(tx); } catch (error) { tx.abort(); reject(error); return; }
      tx.oncomplete = () => resolve(result);
      tx.onerror = () => reject(tx.error || new Error('خطای ذخیره‌سازی محلی'));
      tx.onabort = () => reject(tx.error || new Error('تراکنش لغو شد'));
    });
  }

  async function list(table) {
    if (!TABLES.includes(table)) throw new Error('جدول ناشناخته است.');
    const db = await openDB();
    const tx = db.transaction(table, 'readonly');
    return requestResult(tx.objectStore(table).getAll());
  }

  async function put(table, value) {
    if (!TABLES.includes(table)) throw new Error('جدول ناشناخته است.');
    const db = await openDB();
    return new Promise((resolve, reject) => {
      const tx = db.transaction(table, 'readwrite');
      const request = tx.objectStore(table).put(value);
      let key;
      request.onsuccess = () => { key = request.result; };
      tx.oncomplete = () => resolve(key);
      tx.onerror = () => reject(tx.error || new Error('خطای ذخیره‌سازی محلی'));
      tx.onabort = () => reject(tx.error || new Error('تراکنش لغو شد'));
    });
  }

  async function remove(table, id) {
    if (!TABLES.includes(table)) throw new Error('جدول ناشناخته است.');
    return transaction([table], 'readwrite', tx => tx.objectStore(table).delete(Number(id)));
  }

  async function countUsers() {
    const db = await openDB();
    const tx = db.transaction('users', 'readonly');
    return requestResult(tx.objectStore('users').count());
  }

  async function deriveKey(passphrase, salt, usages) {
    const material = await crypto.subtle.importKey('raw', encoder.encode(passphrase), 'PBKDF2', false, ['deriveKey']);
    return crypto.subtle.deriveKey(
      { name: 'PBKDF2', salt, iterations: 310000, hash: 'SHA-256' },
      material,
      { name: 'AES-GCM', length: 256 },
      false,
      usages
    );
  }

  async function hashPassword(password, salt) {
    const material = await crypto.subtle.importKey('raw', encoder.encode(password), 'PBKDF2', false, ['deriveBits']);
    const bits = await crypto.subtle.deriveBits({ name: 'PBKDF2', salt, iterations: 310000, hash: 'SHA-256' }, material, 256);
    return Array.from(new Uint8Array(bits), b => b.toString(16).padStart(2, '0')).join('');
  }

  function randomBytes(size) {
    return crypto.getRandomValues(new Uint8Array(size));
  }
  function toBase64(bytes) {
    let binary = '';
    bytes.forEach(byte => binary += String.fromCharCode(byte));
    return btoa(binary);
  }
  function fromBase64(value) {
    return Uint8Array.from(atob(value), char => char.charCodeAt(0));
  }

  async function setupAdmin({ username, password, full_name }) {
    if (!username || !password || password.length < 8 || !full_name) throw new Error('نام، نام کاربری و رمز حداقل ۸ حرفی لازم است.');
    if (await countUsers()) throw new Error('مدیر قبلاً ساخته شده است.');
    const salt = randomBytes(16);
    const password_hash = await hashPassword(password, salt);
    await put('users', { id: 1, username: String(username).trim(), full_name: String(full_name).trim(), password_hash, password_salt: toBase64(salt), role: 'admin', created_at: new Date().toISOString() });
    unlockedAt = Date.now();
    return true;
  }

  async function login(username, password) {
    const users = await list('users');
    const user = users.find(item => item.username === String(username).trim());
    if (!user) throw new Error('نام کاربری یا رمز عبور نادرست است.');
    const actual = await hashPassword(password, fromBase64(user.password_salt));
    if (actual !== user.password_hash) throw new Error('نام کاربری یا رمز عبور نادرست است.');
    unlockedAt = Date.now();
    sessionExpiresAt = Date.now() + SESSION_DURATION;
    try { localStorage.setItem(SESSION_KEY, JSON.stringify({ userId: user.id, expiresAt: sessionExpiresAt })); } catch {}
    return { id: user.id, username: user.username, full_name: user.full_name, role: user.role };
  }

  async function resumeSession() {
    let saved;
    try { saved = JSON.parse(localStorage.getItem(SESSION_KEY) || 'null'); } catch {}
    if (!saved || !saved.userId || !saved.expiresAt || Date.now() >= Number(saved.expiresAt)) { lock(); return null; }
    const user = (await list('users')).find(item => Number(item.id) === Number(saved.userId));
    if (!user) { lock(); return null; }
    sessionExpiresAt = Number(saved.expiresAt);
    unlockedAt = Date.now();
    return { id: user.id, username: user.username, full_name: user.full_name, role: user.role };
  }
  async function changePassword(oldPassword, newPassword) {
    if (!newPassword || newPassword.length < 8) throw new Error('رمز جدید باید حداقل ۸ حرف باشد.');
    const users = await list('users');
    const user = users.find(item => item.id === 1);
    if (!user) throw new Error('حساب مدیر پیدا نشد.');
    const actual = await hashPassword(oldPassword || '', fromBase64(user.password_salt));
    if (actual !== user.password_hash) throw new Error('رمز فعلی نادرست است.');
    const salt = randomBytes(16);
    user.password_salt = toBase64(salt);
    user.password_hash = await hashPassword(newPassword, salt);
    await put('users', user);
    sessionExpiresAt = Date.now() + SESSION_DURATION;
    try { localStorage.setItem(SESSION_KEY, JSON.stringify({ userId: user.id, expiresAt: sessionExpiresAt })); } catch {}
    unlockedAt = Date.now();
    return true;
  }
  function touch() { if (isUnlocked()) unlockedAt = Date.now(); }
  function isUnlocked() { return !!unlockedAt && Date.now() < sessionExpiresAt; }
  function lock() { unlockedAt = 0; sessionExpiresAt = 0; try { localStorage.removeItem(SESSION_KEY); } catch {} }

  async function snapshot() {
    const tables = {};
    for (const table of TABLES) tables[table] = await list(table);
    return { app: 'baradaran-mohammadi', format: 1, created_at: new Date().toISOString(), tables };
  }

  async function replaceAll(tables) {
    for (const table of TABLES) {
      if (!Array.isArray(tables[table])) throw new Error('ساختار جدول ' + table + ' معتبر نیست.');
    }
    const db = await openDB();
    await new Promise((resolve, reject) => {
      const tx = db.transaction([...TABLES], 'readwrite');
      for (const table of TABLES) {
        const store = tx.objectStore(table);
        store.clear();
        for (const row of tables[table]) store.put(row);
      }
      tx.oncomplete = resolve;
      tx.onerror = () => reject(tx.error || new Error('ذخیره اطلاعات ناموفق بود.'));
      tx.onabort = () => reject(tx.error || new Error('ذخیره اطلاعات لغو شد.'));
    });
    return true;
  }

  async function exportEncrypted(passphrase) {
    if (!passphrase || passphrase.length < 10) throw new Error('رمز بک‌آپ باید حداقل ۱۰ حرف باشد.');
    const payload = encoder.encode(JSON.stringify(await snapshot()));
    const salt = randomBytes(16);
    const iv = randomBytes(12);
    const key = await deriveKey(passphrase, salt, ['encrypt']);
    const ciphertext = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, payload);
    return {
      app: 'baradaran-mohammadi',
      backup_format: 1,
      cipher: 'AES-256-GCM',
      kdf: 'PBKDF2-SHA256',
      iterations: 310000,
      salt: toBase64(salt),
      iv: toBase64(iv),
      ciphertext: toBase64(new Uint8Array(ciphertext))
    };
  }

  async function validateSnapshot(data) {
    if (!data || data.app !== 'baradaran-mohammadi' || data.format !== 1 || !data.tables) throw new Error('ساختار فایل پشتیبان معتبر نیست.');
    for (const table of TABLES) {
      if (!Array.isArray(data.tables[table])) throw new Error('ساختار جدول ' + table + ' در فایل پشتیبان معتبر نیست.');
      for (const row of data.tables[table]) {
        if (!row || typeof row !== 'object' || !Number.isInteger(Number(row.id)) || Number(row.id) < 1) throw new Error('شناسه یکی از رکوردها معتبر نیست.');
      }
    }
    return data;
  }

  async function decryptBackup(document, passphrase) {
    if (!document || document.app !== 'baradaran-mohammadi' || document.backup_format !== 1 || document.cipher !== 'AES-256-GCM') throw new Error('فرمت یا الگوریتم بک‌آپ پشتیبانی نمی‌شود.');
    const key = await deriveKey(passphrase, fromBase64(document.salt), ['decrypt']);
    let plain;
    try {
      plain = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: fromBase64(document.iv) }, key, fromBase64(document.ciphertext));
    } catch {
      throw new Error('رمز بک‌آپ نادرست است یا فایل آسیب دیده است.');
    }
    return validateSnapshot(JSON.parse(decoder.decode(plain)));
  }

  async function importEncrypted(document, passphrase) {
    const data = await decryptBackup(document, passphrase);
    await replaceAll(data.tables);
    lock();
    return { restored_at: new Date().toISOString(), created_at: data.created_at };
  }

  root.BMLocal = Object.freeze({ TABLES, openDB, list, put, remove, countUsers, setupAdmin, login, resumeSession, changePassword, touch, isUnlocked, lock, snapshot, replaceAll, exportEncrypted, decryptBackup, importEncrypted });
})(window);
