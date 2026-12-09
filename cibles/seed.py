#!/usr/bin/env python3
"""Installé dans lab-cibles (/srv/labo/seed.py, root), lancé au boot par labo-seed.service.

Replante les flags de /srv/labo/flags/<groupe>/<nom>.txt dans les cibles : Juice Shop et VAmPI
perdent leurs données à chaque redémarrage, DVWA à chaque « Reset Database ». Idempotent.
"""
import http.cookiejar, json, os, re, subprocess, sys, time, urllib.parse, urllib.request

ROOT = "/srv/labo"
F = {g: {f[:-4]: open(f"{ROOT}/flags/{g}/{f}").read().strip() for f in os.listdir(f"{ROOT}/flags/{g}")}
     for g in os.listdir(f"{ROOT}/flags")}


def sh(*cmd, check=True):
    return subprocess.run(cmd, check=check, capture_output=True, text=True).stdout


def wait(url, tries=120):
    for _ in range(tries):
        try:
            return urllib.request.urlopen(url, timeout=3).read()
        except Exception:
            time.sleep(2)
    sys.exit(f"{url} ne répond pas")


def req(opener, url, data=None, token=None):
    h = {"Content-Type": "application/json"} if isinstance(data, dict) else {}
    if token:
        h["Authorization"] = f"Bearer {token}"
    body = json.dumps(data).encode() if isinstance(data, dict) else data
    return opener.open(urllib.request.Request(url, body, h), timeout=10).read().decode()


plain = urllib.request.build_opener()

# Défis perso : un conteneur par groupe, qui ne monte que ses propres flags.
for name, port in (("defis-main", 8000), ("defis-lfi", 8001), ("defis-cmdi", 8002)):
    sh("docker", "rm", "-f", name, check=False)
    sh("docker", "run", "-d", "--name", name, "--restart", "unless-stopped", "--memory", "96m", "--user", "65534",
       "-p", f"{port}:8000", "-v", f"{ROOT}/defis/app.py:/app.py:ro", "-v", f"{ROOT}/flags/{name}:/flags:ro",
       "python:3.12-alpine", "python", "-u", "/app.py")

# DVWA : base créée, table de secrets, fichiers de flags lisibles par www-data.
wait("http://127.0.0.1:8080/login.php")
jar = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
tok = re.search(r"user_token' value='(\w+)'", req(jar, "http://127.0.0.1:8080/setup.php"))[1]
req(jar, "http://127.0.0.1:8080/setup.php", urllib.parse.urlencode({"create_db": "Create / Reset Database", "user_token": tok}).encode())
d = F["dvwa"]
for _ in range(60):  # au boot, MariaDB démarre après le serveur web de DVWA
    if subprocess.run(("docker", "exec", "dvwa-db", "mariadb", "-udvwa", "-pp@ssw0rd", "dvwa", "-e", "SELECT 1"),
                      capture_output=True).returncode == 0:
        break
    time.sleep(2)
sh("docker", "exec", "dvwa-db", "mariadb", "-udvwa", "-pp@ssw0rd", "dvwa", "-e",
   "DROP TABLE IF EXISTS secrets; CREATE TABLE secrets (id INT, label VARCHAR(64), value VARCHAR(128));"
   f"INSERT INTO secrets VALUES (1, 'flag', '{d['sqli']}');")
sh("docker", "exec", "dvwa", "sh", "-c", "mkdir -p /var/flags && " + " && ".join(
    f"echo '{d[n]}' > /var/flags/dvwa-{n}.txt" for n in ("cmdi", "lfi", "upload")) + " && chmod 644 /var/flags/*")

# Juice Shop : redémarré pour repartir d'une base propre, puis compte du flag (hash MD5 du mot de passe).
sh("docker", "restart", "juice-shop")
time.sleep(5)
wait("http://127.0.0.1:3000/rest/admin/application-version")
pw = F["juice"]["password"]
req(plain, "http://127.0.0.1:3000/api/Users", {"email": "flagholder-c868@lab.local", "password": pw, "passwordRepeat": pw})

# VAmPI : base réinitialisée, utilisateur au mot de passe-flag, livre au secret-flag.
wait("http://127.0.0.1:5000/")
req(plain, "http://127.0.0.1:5000/createdb")
v = F["vampi"]
req(plain, "http://127.0.0.1:5000/users/v1/register", {"username": "flagkeeper", "password": v["password"], "email": "flagkeeper@lab.local"})
t = json.loads(req(plain, "http://127.0.0.1:5000/users/v1/login", {"username": "flagkeeper", "password": v["password"]}))["auth_token"]
req(plain, "http://127.0.0.1:5000/books/v1", {"book_title": "carnet-flagkeeper", "secret": v["book"]}, t)

print("flags replantés :", ", ".join(f"{g}/{n}" for g in F for n in F[g]))
