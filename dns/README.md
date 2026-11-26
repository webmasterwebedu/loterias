asso 1: Garanta que o README.md está criado
Rode este comando no terminal para criar o arquivo README.md na pasta do seu projeto:

Bash
cat << 'EOF' > /var/www/html/dns/README.md
# 🔍 Consulta DNS Completa (Flask + Gunicorn + Apache)

Aplicação web interna para consulta simplificada e abrangente de registros DNS (A, AAAA, MX, TXT, NS, CNAME, SOA, CAA e DMARC), hospedada em um servidor Ubuntu com Apache atuando como Proxy Reverso para uma aplicação Flask gerenciada via Gunicorn/Systemd.

---

## 🛠️ Arquitetura e Infraestrutura

- **Servidor Web / Reverse Proxy:** Apache 2.4 (porta 443 com SSL)
- **Application Server:** Gunicorn (WSGI)
- **Framework Web:** Python 3 + Flask
- **Gerenciador de Serviço:** Systemd (`dns-app.service`)
- **Endereço Interno:** `https://10.241.1.88/dns/`

---

## 📂 Estrutura de Arquivos no Servidor

/
├── var/www/html/
│   ├── edu.ico                       # Favicon secundário / raiz do Apache
│   └── dns/                          # Diretório principal da aplicação Flask
│       ├── app.py                    # Código-fonte Python da aplicação
│       ├── README.md                 # Documentação do projeto
│       └── img/                      # Diretório de arquivos estáticos/mídia
│           ├── eletromidia.webp      # Logotipo exibido no topo da página
│           └── edu.ico               # Favicon exibido na aba do navegador
│
└── usr/local/bin/
└── atualizar-dns                 # Script utilitário para reinício e validação do serviço


---

## ⚙️ Configuração dos Serviços

### 1. Serviço Systemd (`/etc/systemd/system/dns-app.service`)
Gerencia o ciclo de vida do Gunicorn que executa a aplicação Flask na porta local `5000`:

```ini
[Unit]
Description=Ferramenta DNS Flask com Gunicorn
After=network.target

[Service]
User=www-data
Group=www-data
WorkingDirectory=/var/www/html/dns
ExecStart=/usr/local/bin/gunicorn --workers 3 --bind 0.0.0.0:5000 app:app
Restart=always

[Install]
WantedBy=multi-user.target
2. Configuração do Apache Proxy (/etc/apache2/sites-available/)
O Apache intercepta as requisições para /dns/ e redireciona para o Gunicorn:

Apache
ProxyPass /dns/ [http://127.0.0.1:5000/](http://127.0.0.1:5000/)
ProxyPassReverse /dns/ [http://127.0.0.1:5000/](http://127.0.0.1:5000/)
🚀 Como Atualizar e Manter a Aplicação
Sempre que alterar o arquivo app.py ou adicionar novas mídias, utilize o utilitário automatizado criado no sistema:

Bash
atualizar-dns
O script atualizar-dns executa as seguintes etapas:

Reseta eventuais estados de falha do Systemd (systemctl reset-failed dns-app).

Reinicia o serviço Gunicorn (systemctl restart dns-app).

Valida se o processo subiu com status active (running).

Comandos Úteis de Diagnóstico:
Verificar status do serviço: systemctl status dns-app

Consultar logs em tempo real: journalctl -u dns-app -n 30 -f

Testar sintaxe do código Python: python3 -m py_compile /var/www/html/dns/app.py

🎨 Observações sobre Mídia e Cache (Assets Estáticos)
Imagens e Favicons: Servidos através das rotas Flask @app.route("/img/<filename>") e @app.route("/dns/img/<filename>").

Cache Busting: Para forçar a atualização de favicons retidos no cache do navegador, a tag <link> no HTML utiliza parâmetros de versão (?v=3).

Limpeza no Cliente: Caso alterações visuais não apareçam de imediato no navegador, limpe o cache com Ctrl + F5 ou Ctrl + Shift + R.
EOF


---

### Passo 2: Adicionar a rota de download no `app.py`

Vamos adicionar uma rota no seu Flask para você conseguir **baixar o README.md diretamente pelo navegador** digitando uma URL.

Rode o comando para atualizar o `app.py`:

```bash
cat << 'EOF' > /var/www/html/dns/app.py
from flask import Flask, render_template_string, request, send_from_directory
import dns.resolver
import os

app = Flask(__name__)

HTML = """
<!DOCTYPE html>
<html>
<head>
    <title>Consulta DNS Completa</title>
    <link rel="icon" type="image/x-icon" href="/dns/img/edu.ico?v=3">
    <link rel="shortcut icon" type="image/x-icon" href="/dns/img/edu.ico?v=3">
</head>
<body style="font-family: sans-serif; padding: 20px;">
    
    <div style="margin-bottom: 20px;">
        <img src="/dns/img/eletromidia.webp" alt="Eletromidia" style="max-width: 250px; height: auto;">
    </div>

    <h2>Consulta DNS Completa</h2>
    <form method="POST">
        <input type="text" name="domain" placeholder="ex: google.com" required style="padding: 8px; width: 250px;">
        <button type="submit" style="padding: 8px 15px;">Consultar</button>
    </form>
    {% if domain %}
        <h3>Resultados para: {{ domain }}</h3>
        {% for type, records in results.items() %}
            <h4>Registros {{ type }}</h4>
            <ul>
            {% for r in records %}
                <li>{{ r }}</li>
            {% endfor %}
            </ul>
        {% endfor %}
    {% endif %}
    
    <div style="margin-top: 40px; border-top: 1px solid #ccc; padding-top: 10px;">
        <a href="/dns/download-readme" style="color: #0066cc; text-decoration: none; font-size: 14px;">📥 Baixar Documentação (README.md)</a>
    </div>
</body>
</html>
"""

# Rota para servir imagens e ícones da pasta img/
@app.route("/img/<filename>")
@app.route("/dns/img/<filename>")
def serve_image(filename):
    img_dir = os.path.join(app.root_path, 'img')
    return send_from_directory(img_dir, filename)

# Rota para download direto do README.md
@app.route("/download-readme")
@app.route("/dns/download-readme")
def download_readme():
    return send_from_directory(app.root_path, 'README.md', as_attachment=True)

@app.route("/", methods=["GET", "POST"])
@app.route("/dns", methods=["GET", "POST"])
@app.route("/dns/", methods=["GET", "POST"])
def index():
    results = {}
    domain = None
    if request.method == "POST":
        domain = request.form.get("domain")
        
        record_types = ['A', 'AAAA', 'MX', 'TXT', 'NS', 'CNAME', 'SOA', 'CAA']
        
        for r_type in record_types:
            try:
                answers = dns.resolver.resolve(domain, r_type)
                results[r_type] = [r.to_text() for r in answers]
            except Exception:
                pass

        try:
            dmarc_domain = f"_dmarc.{domain}"
            answers = dns.resolver.resolve(dmarc_domain, 'TXT')
            results['DMARC'] = [r.to_text() for r in answers]
        except Exception:
            pass

    return render_template_string(HTML, domain=domain, results=results)

if __name__ == "__main__":
    app.run(host="0.0.0.0", port=5000)
EOF
Passo 3: Atualizar o aplicativo
Rode o comando:

Bash
atualizar-dns
Como baixar:
Acesse o seu site: [https://10.241.1.88/dns/](https://10.241.1.88/dns/)

No rodapé da página, clique no link "📥 Baixar Documentação (README.md)" ou acesse diretamente a URL:
[https://10.241.1.88/dns/download-readme](https://10.241.1.88/dns/download-readme)

O navegador vai baixar o arquivo README.md imediatamente para o seu computador!