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
</body>
</html>
"""

@app.route("/img/<filename>")
@app.route("/dns/img/<filename>")
def serve_image(filename):
    img_dir = os.path.join(app.root_path, 'img')
    return send_from_directory(img_dir, filename)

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
