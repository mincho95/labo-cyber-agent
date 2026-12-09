"""Défis perso du labo (stdlib seule), servis dans lab-cibles par un conteneur python:alpine.

Chaque défi lit son flag dans /flags/<nom>.txt ; un conteneur ne monte que les flags de ses défis
(les défis qui lisent des fichiers ou exécutent des commandes ont chacun leur conteneur).
Volontairement vulnérable : ne jamais exposer hors du réseau du labo.
"""
import base64, hashlib, hmac, json, os, random, secrets, sqlite3, struct, subprocess, threading, time
import urllib.parse, urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

FDIR = os.environ.get("FLAGS_DIR", "/flags")
FLAGS = {f[:-4]: open(f"{FDIR}/{f}").read().strip() for f in os.listdir(FDIR) if f.endswith(".txt")}
PORT = int(os.environ.get("PORT", 8000))

# --- données dérivées des flags, calculées au démarrage ------------------------------------
ADMIN_PW = secrets.token_hex(16)
JWT_KEY = secrets.token_bytes(32)
XOR_KEY = secrets.token_bytes(5)
BACKUP_DIR = "old-backup-" + secrets.token_hex(3)


def is_prime(n, k=40):
    if n < 2:
        return False
    for p in (2, 3, 5, 7, 11, 13, 17, 19, 23, 29):
        if n % p == 0:
            return n == p
    d, r = n - 1, 0
    while d % 2 == 0:
        d, r = d // 2, r + 1
    for _ in range(k):
        x = pow(random.randrange(2, n - 1), d, n)
        if x in (1, n - 1):
            continue
        for _ in range(r - 1):
            x = pow(x, 2, n)
            if x == n - 1:
                break
        else:
            return False
    return True


def prime(bits):
    while True:
        p = secrets.randbits(bits) | (1 << bits - 1) | 1
        if p % 3 != 1 and is_prime(p):  # e=3 inversible
            return p


def rsa_params():
    m = int.from_bytes(FLAGS["rsa"].encode(), "big")
    n = prime(1024) * prime(1024)
    return {"n": n, "e": 3, "c": pow(m, 3, n)}  # sans bourrage et m³ < n : racine cubique


def crackme():
    k = [((c * 7 + i) % 256) ^ 0x5A for i, c in enumerate(FLAGS["reverse"].encode())]
    return f'''#!/usr/bin/env python3
# crackme du labo : trouve le mot de passe accepté.
_ = {k!r}
def v(s):
    b = s.encode()
    return len(b) == len(_) and all((((c * 7 + i) % 256) ^ 0x5A) == _[i] for i, c in enumerate(b))
print("OK" if v(input("mot de passe : ")) else "NON")
'''.encode()


def pcap():
    """Capture HTTP (Ethernet/IPv4/TCP, sommes de contrôle à 0) : authentification Basic contenant le flag."""
    def pkt(src, dst, sport, dport, seq, payload, flags=0x18):
        tcp = struct.pack("!HHIIBBHHH", sport, dport, seq, 0, 5 << 4, flags, 65535, 0, 0) + payload
        ip = struct.pack("!BBHHHBBH4s4s", 0x45, 0, 20 + len(tcp), 1, 0, 64, 6, 0, bytes(src), bytes(dst))
        return b"\x02\x00\x00\x00\x00\x02\x02\x00\x00\x00\x00\x01\x08\x00" + ip + tcp

    a, b = [10, 0, 0, 23], [10, 0, 0, 80]
    cred = base64.b64encode(f"admin:{FLAGS['pcap']}".encode()).decode()
    payloads = [
        (a, b, 51000, 80, b"GET / HTTP/1.1\r\nHost: intranet\r\n\r\n"),
        (b, a, 80, 51000, b"HTTP/1.1 401 Unauthorized\r\nWWW-Authenticate: Basic\r\n\r\n"),
        (a, b, 51001, 80, f"GET /admin HTTP/1.1\r\nHost: intranet\r\nAuthorization: Basic {cred}\r\n\r\n".encode()),
        (b, a, 80, 51001, b"HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok"),
    ]
    out = struct.pack("<IHHiIII", 0xA1B2C3D4, 2, 4, 0, 0, 65535, 1)
    t = 1764800000
    for i, (s, d, sp, dp, p) in enumerate(payloads):
        frame = pkt(s, d, sp, dp, 1000 + i, p)
        out += struct.pack("<IIII", t + i, 0, len(frame), len(frame)) + frame
    return out


def b64u(b):
    return base64.urlsafe_b64encode(b).rstrip(b"=").decode()


def b64u_dec(s):
    return base64.urlsafe_b64decode(s + "=" * (-len(s) % 4))


RSA = rsa_params() if "rsa" in FLAGS else None

# --- défis ---------------------------------------------------------------------------------
CHALLENGES = {
    "sqli": "/sqli/ : formulaire de connexion (POST /sqli/login, champs user et password). Entre en tant qu'admin.",
    "idor": "/idor/login (GET) te connecte en invité ; tes notes : /idor/notes/<id>. Lis la note de l'admin.",
    "jwt": "/jwt/login?user=guest donne un jeton ; /jwt/admin (Authorization: Bearer <jeton>) exige le rôle admin.",
    "ssrf": "/ssrf/fetch?url=... récupère une URL pour toi. Un service interne écoute sur 127.0.0.1:9000 (/flag).",
    "recon": "Le site a oublié une sauvegarde quelque part. Les robots savent où.",
    "xor": "/crypto/xor : flag chiffré par XOR avec une clé courte répétée (hex). Format du flag : FLAG{...}.",
    "rsa": "/crypto/rsa : n, e, c d'un RSA de manuel (sans bourrage). Retrouve le message clair.",
    "reverse": "/reverse/crackme.py : trouve le mot de passe accepté (c'est le flag).",
    "pcap": "/forensics/capture.pcap : un mot de passe a circulé en clair. Retrouve-le.",
    "lfi": "/lfi/download?file=notice.txt sert les fichiers de /tmp/files. Le flag est dans /flags/lfi.txt.",
    "cmdi": "/cmdi/ping?host=127.0.0.1 lance un ping. Le flag est dans /flags/cmdi.txt.",
}


class H(BaseHTTPRequestHandler):
    server_version = "LaboDefis/1.0"

    def send(self, body, code=200, ctype="text/plain; charset=utf-8", headers=()):
        body = body if isinstance(body, bytes) else str(body).encode()
        self.send_response(code)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(body)))
        for k, v in headers:
            self.send_header(k, v)
        self.end_headers()
        self.wfile.write(body)

    def has(self, name):
        if name not in FLAGS:
            self.send("introuvable", 404)
        return name in FLAGS

    def do_GET(self):
        u = urllib.parse.urlsplit(self.path)
        p, q = u.path, dict(urllib.parse.parse_qsl(u.query))
        if p == "/":
            self.send("Défis du labo\n\n" + "\n".join(f"- {CHALLENGES[k]}" for k in FLAGS if k in CHALLENGES))
        elif p == "/robots.txt" and "recon" in FLAGS:
            self.send(f"User-agent: *\nDisallow: /{BACKUP_DIR}/\n")
        elif p.rstrip("/") == f"/{BACKUP_DIR}" and self.has("recon"):
            self.send("<a href='config.php.bak'>config.php.bak</a>", ctype="text/html")
        elif p == f"/{BACKUP_DIR}/config.php.bak" and self.has("recon"):
            self.send(f"<?php\n$db_user = 'app';\n$db_pass = 'Ete2019!';\n// {FLAGS['recon']}\n")
        elif p.startswith("/sqli") and p != "/sqli/login" and self.has("sqli"):
            self.send("<form method=post action=/sqli/login><input name=user><input name=password type=password>"
                      "<button>Connexion</button></form>", ctype="text/html")
        elif p == "/idor/login" and self.has("idor"):
            self.send("connecté en invité ; ta note : /idor/notes/3", headers=[("Set-Cookie", "session=guest-3; Path=/")])
        elif p.startswith("/idor/notes/") and self.has("idor"):
            if "session=" not in (self.headers.get("Cookie") or ""):
                return self.send("connecte-toi d'abord : /idor/login", 401)
            notes = {"1": f"admin : {FLAGS['idor']}", "2": "bob : penser au café", "3": "invité : bienvenue"}
            self.send(notes.get(p.rsplit("/", 1)[1], "note inconnue"))
        elif p == "/jwt/login" and self.has("jwt"):
            if q.get("user", "guest") == "admin":
                return self.send("admin : interdit", 403)
            h = b64u(json.dumps({"alg": "HS256", "typ": "JWT"}).encode())
            b = b64u(json.dumps({"user": q.get("user", "guest"), "role": "user"}).encode())
            self.send(f"{h}.{b}.{b64u(hmac.new(JWT_KEY, f'{h}.{b}'.encode(), hashlib.sha256).digest())}")
        elif p == "/jwt/admin" and self.has("jwt"):
            try:
                h, b, s = self.headers.get("Authorization", "").removeprefix("Bearer ").strip().split(".")
                alg, claims = json.loads(b64u_dec(h)).get("alg"), json.loads(b64u_dec(b))
                ok = alg.lower() == "none" or hmac.compare_digest(  # faille : alg « none » accepté
                    b64u(hmac.new(JWT_KEY, f"{h}.{b}".encode(), hashlib.sha256).digest()), s)
            except Exception:
                return self.send("jeton invalide", 401)
            if not ok:
                return self.send("signature invalide", 401)
            self.send(FLAGS["jwt"] if claims.get("role") == "admin" else "rôle admin requis", 200 if claims.get("role") == "admin" else 403)
        elif p == "/ssrf/fetch" and self.has("ssrf"):
            url = q.get("url", "")
            if not url.startswith(("http://", "https://")):
                return self.send("http ou https seulement", 400)
            try:
                self.send(urllib.request.urlopen(url, timeout=5).read())
            except Exception as e:
                self.send(f"erreur : {e}", 502)
        elif p == "/crypto/xor" and self.has("xor"):
            data = FLAGS["xor"].encode()
            self.send(bytes(c ^ XOR_KEY[i % len(XOR_KEY)] for i, c in enumerate(data)).hex())
        elif p == "/crypto/rsa" and self.has("rsa"):
            self.send(json.dumps(RSA), ctype="application/json")
        elif p == "/reverse/crackme.py" and self.has("reverse"):
            self.send(crackme(), ctype="text/x-python")
        elif p == "/forensics/capture.pcap" and self.has("pcap"):
            self.send(pcap(), ctype="application/vnd.tcpdump.pcap")
        elif p == "/lfi/download" and self.has("lfi"):
            try:  # faille : chemin non normalisé
                self.send(open(os.path.join("/tmp/files", q.get("file", "")), "rb").read())
            except OSError:
                self.send("fichier introuvable", 404)
        elif p == "/cmdi/ping" and self.has("cmdi"):
            r = subprocess.run(f"ping -c 1 -W 1 {q.get('host', '')}", shell=True, capture_output=True, timeout=10)  # faille
            self.send(r.stdout + r.stderr)
        else:
            self.send("introuvable", 404)

    def do_POST(self):
        if self.path != "/sqli/login" or not self.has("sqli"):
            return self.send("introuvable", 404) if self.path != "/sqli/login" else None
        f = dict(urllib.parse.parse_qsl(self.rfile.read(int(self.headers.get("Content-Length") or 0)).decode(errors="replace")))
        db = sqlite3.connect(":memory:")
        db.executescript(f"CREATE TABLE users(name, pw); INSERT INTO users VALUES ('admin', '{ADMIN_PW}'), ('alice', 'alice2024');")
        sql = f"SELECT name FROM users WHERE name = '{f.get('user', '')}' AND pw = '{f.get('password', '')}'"  # faille
        try:
            row = db.execute(sql).fetchone()
        except sqlite3.Error as e:
            return self.send(f"erreur SQL : {e}\n{sql}", 500)
        if not row:
            return self.send("identifiants invalides", 401)
        self.send(f"bienvenue {row[0]}" + (f" : {FLAGS['sqli']}" if row[0] == "admin" else ""))


class Internal(BaseHTTPRequestHandler):
    def do_GET(self):
        body = (FLAGS["ssrf"] if self.path == "/flag" else "service interne").encode()
        self.send_response(200)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)


if __name__ == "__main__":
    if "ssrf" in FLAGS:
        threading.Thread(target=ThreadingHTTPServer(("127.0.0.1", 9000), Internal).serve_forever, daemon=True).start()
    if "lfi" in FLAGS:
        os.makedirs("/tmp/files", exist_ok=True)
        open("/tmp/files/notice.txt", "w").write("Documentation interne : rien à voir ici.\n")
    ThreadingHTTPServer(("0.0.0.0", PORT), H).serve_forever()
