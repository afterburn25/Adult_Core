#!/usr/bin/env python3
"""Two actual applications over loopback HTTP and isolated MariaDB databases."""

import argparse
import base64
import hmac
import http.client
from html.parser import HTMLParser
from http.cookies import SimpleCookie
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
from contextlib import contextmanager
from datetime import datetime, timedelta, timezone
from io import BytesIO
from urllib.parse import parse_qs, urlencode, urljoin, urlsplit
from zipfile import ZipFile

from beta14_installed_upgrade_acceptance import pro_agent_fixture, stop_server


ROOT = Path(__file__).resolve().parents[1]
FIXTURES = ROOT / "tests/fixtures"
CAJUN_SOURCE = "6331d5ea0f2ef8262f4ad0da0d716c46b82a5d4e"
PRODUCTS = {
    "PRO-MONTH": ("pro", "month"),
    "PRO": ("pro", "once"),
    "PRO-YEAR": ("pro", "year"),
    "LITE": ("lite", "once"),
    "LITE-MONTH": ("lite", "month"),
    "LITE-YEAR": ("lite", "year"),
}
PREFIX = "SOFTWARE-ADULT-CORE-"
ADD_ON = PREFIX + "MODULE-E2E"
ISSUER_PORT = 18091
LICENSE_ADMIN = "/admin/index.php?view=studio-licenses"
CATALOG_ADMIN = "/admin/index.php?view=catalog"
SOFTWARE_PORTAL = "/portal/index.php?software=1"
OWNER_PASSWORD = "Disposable Cajun Web owner password"
CLIENT_PASSWORD = "Disposable Cajun Web customer password"
ISSUER_PHP_RESTRICTIONS = ["-d", "allow_url_fopen=0", "-d",
                           "disable_functions=curl_init,curl_exec,curl_multi_exec,mail,stream_socket_client,fsockopen,pfsockopen"]


class AdminForms(HTMLParser):
    """Read the real hidden action, record and CSRF fields from rendered forms."""

    def __init__(self, page):
        super().__init__()
        self.forms = []
        self.current = None
        self.created_key = None
        self.feed(page)

    def handle_starttag(self, tag, attrs):
        fields = dict(attrs)
        if tag == "input" and fields.get("id") == "created-license-key":
            self.created_key = fields.get("value")
        if tag == "form" and fields.get("method", "").lower() == "post":
            self.current = {}
        if tag == "input" and self.current is not None and fields.get("type") == "hidden" and fields.get("name"):
            self.current[fields["name"]] = fields.get("value", "")

    def handle_endtag(self, tag):
        if tag == "form" and self.current is not None:
            self.forms.append(self.current)
            self.current = None

    def action(self, name, **match):
        matching = [f for f in self.forms if f.get("action") == name and all(f.get(k) == v for k, v in match.items())]
        require(len(matching) == 1 and matching[0].get("csrf"), f"Expected one CSRF-protected owner form for {name}")
        return matching[0]


class FixtureSession:
    def __init__(self):
        self.cookies = SimpleCookie()
        self.location = ""
        self.content_type = ""

    def request(self, path, fields=None, package=None, binary=False):
        connection = http.client.HTTPConnection("127.0.0.1", ISSUER_PORT, timeout=8)
        headers = {"Cookie": "; ".join(f"{key}={value.value}" for key, value in self.cookies.items())}
        try:
            if fields is None:
                connection.request("GET", path, headers=headers)
            else:
                if package is None:
                    headers["Content-Type"] = "application/x-www-form-urlencoded"
                    body = urlencode(fields)
                else:
                    boundary = "Fixture" + secrets.token_hex(16)
                    headers["Content-Type"] = f"multipart/form-data; boundary={boundary}"
                    parts = [f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode()
                             for name, value in fields.items()]
                    parts.append((f'--{boundary}\r\nContent-Disposition: form-data; name="package"; '
                                  'filename="new-core-fixture.zip"\r\nContent-Type: application/zip\r\n\r\n').encode())
                    body = b"".join([*parts, package, f"\r\n--{boundary}--\r\n".encode()])
                connection.request("POST", path, body=body, headers=headers)
            response = connection.getresponse()
            self.location = response.getheader("Location", "")
            self.content_type = response.getheader("Content-Type", "")
            for name, value in response.getheaders():
                if name.lower() == "set-cookie":
                    self.cookies.load(value)
            content = response.read(2_000_000)
            return response.status, content if binary else content.decode()
        finally:
            connection.close()

    def login(self, path="/admin/index.php?view=login", email="owner@example.test", password=OWNER_PASSWORD):
        status, page = self.request(path)
        require(status == 200, f"Cajun sign-in form failed with HTTP {status}")
        fields = AdminForms(page).action("login")
        status, _ = self.request(path, {**fields, "email": email, "password": password})
        require(status in (302, 303), f"Cajun sign-in failed with HTTP {status}")

    def license_page(self, query=""):
        return self.page(LICENSE_ADMIN + query)

    def page(self, path):
        status, page = self.request(path)
        require(status == 200, f"Authenticated Cajun page returned HTTP {status}")
        return page

    def submit(self, fields, path=LICENSE_ADMIN, package=None, **values):
        status, _ = self.request(path, {**fields, **values}, package)
        require(status in (302, 303), f"Cajun owner action {fields['action']} returned HTTP {status}")

    def transition(self, page, license_id, transition):
        fields = AdminForms(page).action("software_license_lifecycle", id=str(license_id), transition=transition)
        self.submit(fields, reason="Disposable owner lifecycle action")


def require(condition, failure):
    if not condition:
        raise AssertionError(failure)


def php(script, args, key=""):
    restrictions = ISSUER_PHP_RESTRICTIONS if script == "cwp_e2e_issuer.php" else []
    completed = subprocess.run(
        ["php", "-d", "zend.exception_ignore_args=1", "-d", "display_errors=0", *restrictions,
         str(FIXTURES / script), *map(str, args)],
        input=key, text=True, capture_output=True, timeout=120, cwd=ROOT,
    )
    require(not key or key not in completed.stdout + completed.stderr, "Fixture leaked its input grant")
    if completed.returncode:
        if script == "cwp_e2e_consumer.php":
            raise AssertionError(f"Consumer {args[0]} failed: {completed.stdout[:1700]} {completed.stderr[:500]}")
        # Issuer logs are private. A PHP exception type and file/line can identify a failed setup step.
        error = next((line for line in completed.stderr.splitlines() if "Fatal error:" in line), "No bounded PHP diagnostic")
        raise AssertionError(f"Issuer {args[0]} failed: {error[:320]}")
    return json.loads(completed.stdout)


def request(port, path, host, payload=None):
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
    try:
        if payload is None:
            connection.request("GET", path, headers={"Host": host})
        else:
            connection.request("POST", path, body=json.dumps(payload), headers={"Host": host, "Content-Type": "application/json"})
        response = connection.getresponse()
        return response.status, response.read(16384)
    finally:
        connection.close()


@contextmanager
def server(site, port, log, runtime=False):
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", port))
        port = probe.getsockname()[1]
    args = ["php", "-d", "zend.exception_ignore_args=1"]
    if runtime:
        # The runtime must consume the fresh signed receipt, with no outbound issuer transport.
        args += ["-d", "allow_url_fopen=0"]
    else:
        args += ISSUER_PHP_RESTRICTIONS
    args += ["-S", f"127.0.0.1:{port}", "-t", "public" if runtime else "."]
    if runtime:
        args.append("public/router.php")
    with log.open("wb") as stream:
        process = subprocess.Popen(args, cwd=site, stdout=stream, stderr=stream)
        try:
            for _ in range(80):
                require(process.poll() is None, "Loopback server exited during startup")
                try:
                    with socket.create_connection(("127.0.0.1", port), timeout=0.2):
                        break
                except OSError:
                    time.sleep(0.05)
            else:
                raise AssertionError("Loopback server did not open its bound port")
            yield port
        finally:
            stop_server(process)


def prepare_issuer(checkout, storage):
    actual = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=checkout, text=True).strip()
    modified = subprocess.check_output(["git", "status", "--porcelain"], cwd=checkout, text=True)
    require(actual == CAJUN_SOURCE and modified == "", "Expected the pristine pinned Cajun Web source")
    site = checkout / "site"
    storage.mkdir(mode=0o700)
    # Use the untouched API entry point, with configuration created exclusively for this run.
    config = {"site_url": "http://127.0.0.1:18091", "storage": str(storage), "key": secrets.token_hex(32),
              "db": {"host": "127.0.0.1", "port": 33306, "name": "cwp_core_e2e", "user": "cwp_e2e",
                     "pass": "disposable-cwp-only", "prefix": "issuer_"}}
    data = base64.b64encode(json.dumps(config).encode()).decode()
    config_path = site / "config.php"
    fd = os.open(config_path, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
    with os.fdopen(fd, "w") as config_file:
        config_file.write("<?php\n"
                          "if (!defined('CWP_SOFTWARE_PRODUCTION_PAYMENTS')) define('CWP_SOFTWARE_PRODUCTION_PAYMENTS', true);\n"
                          f"return json_decode(base64_decode('{data}'), true, 8, JSON_THROW_ON_ERROR);\n")
    return config_path


def prepare_consumer(site):
    site.mkdir(mode=0o700)
    shutil.copytree(ROOT / "src", site / "src")
    shutil.copytree(ROOT / "config/editions", site / "config/editions")
    (site / "public").mkdir()
    for name in (".htaccess", "index.php", "router.php"):
        shutil.copy2(ROOT / "public" / name, site / "public" / name)
    (site / "install").mkdir()
    (site / "storage").mkdir(mode=0o700)


def verify_new_software(issuer_site):
    name = "NOVEL-" + secrets.token_hex(6).upper()
    family = "SOFTWARE-" + name
    domain = name.lower() + ".example.test"
    expected = {f"{family}-{edition}{suffix}": (term, seats)
                for edition, seats in (("BASE", 1), ("PLUS", 2))
                for term, suffix in (("once", ""), ("month", "-MONTH"), ("year", "-YEAR"))}
    package = verify_new_software_registration("Novel " + name.removeprefix("NOVEL-"))
    product = php("cwp_e2e_issuer.php", ["generic-catalog", issuer_site, family, domain])
    require(product.get("packages") == 1 and len(product["offers"]) == len(expected)
            and set(product["offers"]) == set(expected), "New software registration lost an edition, term, or shared package")
    for sku, (term, seats) in expected.items():
        grant = php("cwp_e2e_issuer.php", ["generic-issue", issuer_site, sku, domain])
        key = grant["key"]
        require(isinstance(key, str) and len(key) >= 8 and grant["term"] == term and grant["seats"] == seats,
                f"{sku} did not issue its reviewed term and installation limit")
        other = next(candidate for candidate in expected if candidate != sku)
        for control, product_id, requested_domain, allowed in (
            ("registered offer", sku, domain, True), ("other offering", other, domain, False),
            ("wrong domain", sku, "unregistered.example.test", False), ("missing SKU", None, domain, False),
        ):
            data = {"license_key": key, "domain": requested_domain}
            if product_id is not None:
                data["product_id"] = product_id
            status, body = request(ISSUER_PORT, "/api/validate.php", "127.0.0.1:18091", data)
            require(status == 200 and json.loads(body).get("authorized") is allowed, f"{sku}: unexpected {control} verdict")
    print("PASS a previously unknown software family: one package, two editions, six reviewed offers and real API validation", flush=True)
    verify_new_software_owner_issue(family + "-PLUS-YEAR", "owner-" + domain, product["release_id"])
    verify_new_software_purchases(issuer_site, family, "paid-" + domain, product["asset_id"], package)


def verify_receiver_config_refuses_http(issuer_site):
    def issuer(action):
        return php("cwp_e2e_issuer.php", [action, issuer_site, PREFIX + "PRO-MONTH", "pro-month.example.test"])

    require(issuer("notification-setup") == {"ready": True}, "Sandbox receiver prerequisites did not prepare")
    before = issuer("notification-state")
    require(before == {"enabled": False, "revision": 0, "attempts": 0, "notifications": 0},
            "Sandbox receiver fixture did not start empty and disabled")
    owner = FixtureSession()
    owner.login()
    path = "/admin/index.php?view=payment-notifications"
    fields = AdminForms(owner.page(path)).action("payments_notification_configure")
    status, page = owner.request(path, {**fields, "owner_password": OWNER_PASSWORD, "enabled": "1",
                                        "webhook_id": "01234567-89ab-cdef-0123-456789abcdef"})
    require(status == 200 and "Receiver configuration requires HTTPS." in page,
            "The authenticated HTTP refusal did not identify the HTTPS requirement")
    require(issuer("notification-state") == before, "The refused HTTP request changed sandbox receiver or payment state")
    print("PASS owner receiver configuration on HTTP shows the HTTPS requirement and leaves sandbox state unchanged", flush=True)


def verify_new_software_registration(name):
    owner = FixtureSession()
    owner.login()
    setup = AdminForms(owner.page(CATALOG_ADMIN)).action("catalog_software_prepare")
    owner.submit(setup, path=CATALOG_ADMIN, confirm="1", owner_password=OWNER_PASSWORD)

    pricing = {}
    for index in range(2):
        for term, price in (("once", "49.00"), ("month", "9.00"), ("year", "90.00")):
            pricing[f"offer_{index}_{term}"] = "1"
            pricing[f"price_{index}_{term}"] = price
    product = {"software_name": name, "software_description": "Disposable universal package for website licensing.",
               "visibility": "draft", "edition_count": "2", "edition_name_0": "Base", "edition_name_1": "Plus"}
    rules = {"max_installations_0": "1", "max_installations_1": "2",
             "domain_mode_0": "required", "domain_mode_1": "required"}
    for step, fields in enumerate((product, pricing, rules), 1):
        page = owner.page(f"{CATALOG_ADMIN}&software_wizard_step={step}")
        form = AdminForms(page).action("catalog_software_wizard_step", wizard_step=str(step))
        owner.submit(form, path=CATALOG_ADMIN, wizard_target=str(step + 1), **fields)

    package = BytesIO()
    with ZipFile(package, "w") as archive:
        archive.writestr("cajunwebpro.json", json.dumps({"title": name, "version": "1.0.0"}))
        archive.writestr("README.txt", "Disposable fixture package")
    page = owner.page(f"{CATALOG_ADMIN}&software_wizard_step=4")
    upload = AdminForms(page).action("catalog_software_wizard_upload", wizard_step="4")
    owner.submit(upload, path=CATALOG_ADMIN, package=package.getvalue(), version="1.0.0",
                 release_notes="Initial disposable release", installation_instructions="Use the assigned website domain.")
    issuer_origin = f"http://127.0.0.1:{ISSUER_PORT}"
    review = urlsplit(urljoin(issuer_origin + CATALOG_ADMIN, owner.location))
    review_fields = parse_qs(review.query)
    require(review.scheme == "http" and review.netloc == f"127.0.0.1:{ISSUER_PORT}"
            and review.path == "/admin/index.php" and review_fields.get("view") == ["catalog"]
            and review_fields.get("software_wizard_step") == ["5"],
            f"Package upload did not enter the local catalog review (path {review.path}, query fields {sorted(review_fields)})")
    review_path = f"{review.path}?{review.query}"
    page = owner.page(review_path)
    require("Create 6 draft offering(s)" in page and "new-core-fixture.zip" in page and name in page,
            "The owner wizard did not show the named private package and six reviewed offers")
    owner.submit(AdminForms(page).action("catalog_software_wizard_create"), path=review_path)
    require("onboarding_variants=6" in urlsplit(owner.location).query,
            "The owner wizard did not confirm six created draft offers")
    print("PASS real Cajun owner registered new software and uploaded a reviewed shared package through the catalog wizard", flush=True)
    return package.getvalue()


def verify_new_software_owner_issue(sku, domain, release_id):
    owner = FixtureSession()
    owner.login()
    expiry = (datetime.now(timezone.utc) + timedelta(days=365)).strftime("%Y-%m-%dT%H:%M")

    def review():
        page = owner.license_page()
        require(f'value="{sku}"' in page, "New annual offer is absent from the owner license form")
        fields = AdminForms(page).action("software_license_review")
        owner.submit(fields, customer_id="1", product_id=sku, license_type="temporary",
                     licensee_name="Disposable buyer", domain=domain, expires_at=expiry)
        page = owner.license_page("&license_review=1")
        require("Review exact customer license" in page and sku in page and domain in page,
                "The owner review did not show the selected offer and domain")
        return page

    private = review()
    require("License issuance is unavailable until a customer release is approved." in private
            and all(form.get("action") != "software_license_issue" for form in AdminForms(private).forms),
            "A private release exposed an owner issuance control")
    approval = AdminForms(private).action("software_product_release_visibility",
                                          release_id=str(release_id), customer_visible="1")
    owner.submit(approval, current_password=OWNER_PASSWORD)
    approved = review()
    confirmation = AdminForms(approved).action("software_license_issue")
    require(confirmation.get("review_token"), "The approved release did not produce a bound owner review")
    owner.submit(confirmation, confirm="1")
    created = owner.license_page()
    key = AdminForms(created).created_key
    require(key and len(key) >= 8 and domain in created and "Annual paid-through" in created and "v1.0.0" in created,
            "The owner confirmation did not display its new key and approved terms")
    require(AdminForms(owner.license_page()).created_key is None, "The owner confirmation displayed the key twice")
    for host, allowed in ((domain, True), ("unregistered.example.test", False)):
        status, body = request(ISSUER_PORT, "/api/validate.php", "127.0.0.1:18091",
                               {"license_key": key, "domain": host, "product_id": sku})
        require(status == 200 and json.loads(body).get("authorized") is allowed,
                "The owner-issued key did not enforce the selected website domain")
    print("PASS real Cajun owner release approval and reviewed website license issuance for a new software family", flush=True)


def send_subscription_notice(subscription_id, event, valid_signature, event_time="2026-07-02T12:00:00.123Z", identity="standard"):
    payload = json.dumps({"eventType": f"net.authorize.customer.subscription.{event}",
                          "notificationId": f"disposable-http-{event}-{subscription_id}-{identity}",
                          "eventDate": event_time,
                          "payload": {"entityName": "subscription", "id": subscription_id}}).encode()
    signature = hmac.new(bytes.fromhex("b" * 128), payload, "sha512").hexdigest()
    connection = http.client.HTTPConnection("127.0.0.1", ISSUER_PORT, timeout=5)
    try:
        connection.request("POST", "/api/software-webhook.php", body=payload if valid_signature else payload + b" ",
                           headers={"Content-Type": "application/json", "X-ANET-Signature": f"sha512={signature}"})
        response = connection.getresponse()
        return response.status, response.read(100)
    finally:
        connection.close()


def verify_new_software_purchases(issuer_site, family, domain, asset_id, package):
    buyer = FixtureSession()
    buyer.login(SOFTWARE_PORTAL, "buyer@example.test", CLIENT_PASSWORD)
    unlicensed = FixtureSession()
    unlicensed.login(SOFTWARE_PORTAL, "unlicensed@example.test", CLIENT_PASSWORD)
    for suffix, seats, cents in (("BASE-MONTH", 1, 900), ("PLUS-YEAR", 2, 9000)):
        sku = family + "-" + suffix

        def issuer(action):
            return php("cwp_e2e_issuer.php", [action, issuer_site, sku, domain])

        def authorized(key, expected):
            status, body = request(ISSUER_PORT, "/api/validate.php", "127.0.0.1:18091",
                                   {"license_key": key, "domain": domain, "product_id": sku})
            require(status == 200 and json.loads(body).get("authorized") is expected,
                    f"{suffix} purchase did not enforce its current payment status")

        def portal_status(expected):
            page = buyer.page(SOFTWARE_PORTAL)
            heading = f'<article class="workspace-card"><h3>{sku}</h3>'
            license_card = page.partition(heading)[2].partition("</article>")[0]
            require(f" · {expected}</p>" in license_card and domain in license_card,
                    f"The customer portal did not show the purchased {suffix} license as {expected}")
            notice = "Software access is suspended until a verified subscription payment clears."
            require((notice in license_card) is (expected == "Payment suspended"),
                    f"The customer portal showed the wrong billing detail for {suffix}")

        grant = issuer("generic-order")
        key = grant["key"]
        require(len(key) >= 8 and grant["seats"] == seats and grant["cents"] == cents,
                f"{suffix} checkout did not retain the selected edition and price")
        download = f"/api/software-download.php?id={asset_id}&license={grant['license_id']}"
        status, _ = FixtureSession().request(download, binary=True)
        require(status == 403, "An unauthenticated request received a software download")
        status, _ = unlicensed.request(download, binary=True)
        require(status == 404, "An unrelated customer received a software download")
        if suffix == "BASE-MONTH":
            page = buyer.page(SOFTWARE_PORTAL)
            require(download.replace("&", "&amp;") in page and "Download ZIP" in page,
                    "The customer portal did not link the newly purchased shared package")
        authorized(key, True)
        status, downloaded = buyer.request(download, binary=True)
        require(status == 200 and buyer.content_type == "application/zip" and downloaded == package,
                "The qualified buyer did not receive the exact registered archive")
        portal_status("Active")
        event = "failed" if suffix == "BASE-MONTH" else "suspended"
        subscription_id = grant["subscription_id"]
        if suffix == "BASE-MONTH":
            require(send_subscription_notice(subscription_id, "cancelled", True, "2026-07-02T13:00:00Z")
                    == (200, b"Accepted"), "Cajun did not acknowledge the cancellation notification")
            authorized(key, True)
            require(send_subscription_notice(subscription_id, event, True, "2026-07-02T14:00:00Z", "after-cancel")
                    == (200, b"Accepted"), "Cajun did not acknowledge the later failure notification")
            authorized(key, True)
        require(send_subscription_notice(subscription_id, event, False) == (403, b"Invalid notification"),
                f"{suffix} webhook accepted a notification with an invalid signature")
        authorized(key, True)
        require(send_subscription_notice(subscription_id, event, True) == (200, b"Accepted"),
                f"{suffix} webhook did not accept the signed {event} notification")
        authorized(key, False)
        status, _ = buyer.request(download, binary=True)
        require(status == 404, "A paid license on a failed-payment hold could download its package")
        portal_status("Payment suspended")
        require(issuer("renewal")["state"] == "renewal_recorded",
                f"{suffix} subscription did not settle its verified renewal")
        authorized(key, True)
        status, downloaded = buyer.request(download, binary=True)
        require(status == 200 and downloaded == package, "Verified recovery did not restore the original package download")
        portal_status("Active")
        require(send_subscription_notice(subscription_id, event, True) == (200, b"Accepted"),
                f"{suffix} webhook did not acknowledge a duplicate notification")
        authorized(key, True)
        if suffix == "PLUS-YEAR":
            require(issuer("cancel-finalize")["state"] == "cancelled", "Verified cancellation did not finalize")
            authorized(key, True)
    print("PASS monthly and annual purchases for the new software preserve edition rules and recover the original key", flush=True)
    print("PASS failed first payments issued no license and verified capture issued exactly one grant for each new subscription", flush=True)
    print("PASS real Cajun customer download permission and exact shared ZIP through failed payment and verified recovery", flush=True)
    print("PASS real Cajun webhook accepts authenticated failed and suspended events and ignores repeats after recovery", flush=True)
    print("PASS a delayed failure from before cancellation blocks access; a later event and ordinary cancellation preserve paid access", flush=True)


def verify_paid_addon(site, issuer, consumer, core_key, core_sku, domain, refresh, public):
    def check(action, key, expected, product=ADD_ON, host=domain, calls=True):
        report = consumer(action, product, key)
        requests = [] if not calls else [{"sku": product, "domain": host, "http": 200,
                                          "authorized": expected == "valid"}]
        require(report == {"result": {"state": expected}, "requests": requests},
                f"Paid add-on {action} did not produce the exact expected verdict: {report}")

    core_path = site / "config/license.php"
    installation_path = site / "storage/install-state.json"
    core_before = (core_path.read_bytes(), installation_path.read_bytes())
    key = issuer("issue", ADD_ON)["key"]
    require(isinstance(key, str) and len(key) >= 8 and key != core_key, "Paid add-on did not receive an independent key")
    check("addon-reject", core_key, "denied")
    require(not (site / "storage/packages/module-licenses/e2e-addon.php").exists(),
            "A rejected core key wrote add-on configuration")
    check("wrong-domain", key, "denied", host="unregistered.example.test")
    check("probe", key, "denied", product=core_sku)
    check("addon-activate", key, "valid")

    require(issuer("deny", ADD_ON)["state"] == "revoked", "Issuer did not revoke the add-on grant")
    check("addon-refresh", key, "denied")
    public(200)
    require(issuer("restore", ADD_ON)["state"] == "active", "Issuer did not restore the add-on grant")
    check("addon-refresh", key, "valid")

    require(issuer("deny", core_sku)["state"] == "suspended", "Issuer did not suspend the core grant")
    refresh("denied")
    public(503)
    check("addon-status", key, "unavailable", calls=False)
    require(issuer("restore", core_sku)["state"] == "active", "Issuer did not restore the core grant")
    refresh("valid")
    public(200)
    check("addon-status", key, "valid", calls=False)
    require((core_path.read_bytes(), installation_path.read_bytes()) == core_before,
            "Paid add-on changed the installed core key or signed edition")
    print("PASS paid add-on: own paid grant; cross-SKU and wrong-host refusals; issuer revocation; core access prerequisite", flush=True)


def verify_product(index, suffix, identity, issuer_site, directory):
    edition, term = identity
    sku = PREFIX + suffix
    domain = suffix.lower() + ".example.test"
    db = f"adult_cwp_e2e_{index}"
    site = directory / suffix
    prepare_consumer(site)

    def issue(action, product=sku):
        return php("cwp_e2e_issuer.php", [action, issuer_site, product, domain])

    def consume(action, product=sku, credential=None):
        return php("cwp_e2e_consumer.php", [action, site, db, product, domain], key if credential is None else credential)

    key = issue("issue")["key"]
    require(isinstance(key, str) and len(key) >= 8, f"{sku} was not issued a real grant")
    installed = consume("install")
    require(installed["result"] == {"sku": sku, "term": term, "edition": edition,
                                   "signed_edition": edition, "sql_edition": edition, "pending_cleanup": True},
            f"{sku} did not select the exact license edition and term")
    probes = installed["requests"]
    require(len(probes) == len(PRODUCTS) and {probe["sku"] for probe in probes} == {PREFIX + item for item in PRODUCTS},
            f"{sku} did not complete all product-bound requests")
    require(all(probe["domain"] == domain and probe["http"] == 200
                and probe["authorized"] is (probe["sku"] == sku) for probe in probes),
            f"{sku} did not produce exactly one conclusive positive response: {probes}")
    wrong = consume("wrong-domain")
    require(wrong == {"result": {"state": "denied"}, "requests": [
        {"sku": sku, "domain": "unregistered.example.test", "http": 200, "authorized": False}]},
        f"{sku} was not conclusively denied on the wrong domain")

    (site / "install").rmdir()
    with server(site, 0, directory / f"{suffix}.log", runtime=True) as port:
        def public(expected):
            status, body = request(port, "/robots.txt", domain)
            marker = f"https://{domain}/sitemap.xml" if expected == 200 else "license authorization required"
            require(status == expected and marker.encode() in body, f"{sku} installed HTTP expected {expected}, got {status}")

        def refresh(expected):
            report = consume("force")
            require(report == {"result": {"state": expected, "verdict": expected}, "requests": [
                {"sku": sku, "domain": domain, "http": 200, "authorized": expected == "valid"}]},
                f"{sku} refresh did not consume the exact issuer verdict: {report}")

        public(200)
        if term == "once":
            if suffix == "PRO":
                owner = FixtureSession()
                owner.login()
                license_id = issue("owner-license-id")["id"]
                owner.transition(owner.license_page(), license_id, "suspend")
                require("Software license is now suspended." in owner.license_page(),
                        "Owner suspend form did not change the license")
            else:
                require(issue("deny")["state"] == "suspended", f"{sku} suspension setup failed")
            refresh("denied")
            public(503)
            if suffix == "PRO":
                owner.transition(owner.license_page(), license_id, "resume")
                require("Software license is now active." in owner.license_page(),
                        "Owner resume form did not reactivate the suspended license")
                print("PASS real Cajun owner suspension and resumption of an installed Pro license", flush=True)
            else:
                require(issue("restore")["state"] == "active", f"{sku} restoration setup failed")
            refresh("valid")
            public(200)
            lifecycle = "suspension blocked access; resumption restored it"
            if suffix == "PRO":
                verify_paid_addon(site, issue, consume, key, sku, domain, refresh, public)
        else:
            require(issue("forged-failure")["state"] == "invalid_signature", f"{sku} accepted a forged failure notification")
            refresh("valid")
            public(200)
            retained_review = suffix == "LITE-MONTH"
            if retained_review:
                require(issue("billing-review")["state"] == "subscription_review", f"{sku} billing review stayed unapplied")
            failure = "subscription_review" if retained_review else "subscription_payment_failed"
            require(issue("failed-payment")["state"] == failure, f"{sku} payment failure stayed unapplied")
            refresh("denied")
            public(503)
            require(issue("renewal-wrong-amount")["state"] == "wrong_amount", f"{sku} accepted a mismatched payment")
            refresh("denied")
            public(503)
            cancelled_during_hold = suffix == "PRO-MONTH"
            if cancelled_during_hold:
                require(issue("cancel")["state"] == "subscription_cancelled", f"{sku} cancellation stayed unapplied")
                refresh("denied")
                public(503)
            require(issue("expire")["state"] == "expired", f"{sku} expiration setup failed")
            refresh("denied")
            public(503)
            require(issue("delayed-payment")["state"] == "renewal_recorded", f"{sku} did not retain a verified older payment in the ledger")
            refresh("denied")
            public(503)
            manually_revoked = suffix == "PRO-YEAR"
            if manually_revoked:
                owner = FixtureSession()
                owner.login()
                license_id = issue("owner-license-id")["id"]
                page = owner.license_page()
                require("Suspended until a verified subscription payment clears." in page,
                        "Owner view did not display the billing hold after a verified failure")
                AdminForms(page).action("software_license_lifecycle", id=str(license_id), transition="suspend")
                owner.transition(page, license_id, "revoke")
                require("Software license is now revoked." in owner.license_page(), "Owner revoke form did not change the license")
                require(issue("renewal-manually-revoked")["state"] == "renewal_recorded_review", f"{sku} renewal did not settle under owner revocation")
                refresh("denied")
                public(503)
                page = owner.license_page()
                require("Suspended until a verified subscription payment clears." not in page,
                        "The owner view retained a cleared billing hold")
                owner.transition(page, license_id, "restore")
                require("Software license is now active." in owner.license_page(), "Owner restore form did not change the license")
                print("PASS authenticated owner license controls and independent billing status on the real Cajun admin page", flush=True)
            else:
                require(issue("renewal")["state"] == "renewal_recorded", f"{sku} renewal did not settle")
            require(issue("failed-payment-replay")["state"] == "replay", f"{sku} reapplied an earlier payment notification")
            require(issue("delayed-failure")["state"] == "ignored_stale_billing_notification",
                    f"{sku} reapplied a distinct older failed-payment notification after recovery")
            refresh("valid")
            public(200)
            if not (cancelled_during_hold or manually_revoked or retained_review):
                require(issue("cancel")["state"] == "subscription_cancelled", f"{sku} cancellation stayed unapplied")
                refresh("valid")
                public(200)
            require(issue("expire")["state"] == "expired", f"{sku} cancelled access did not reach its time boundary")
            refresh("denied")
            public(503)
            lifecycle = "failed payment blocked access; replay and out-of-order notices preserved the current decision; verified renewal restored billing access"
    print(f"PASS {sku}: installed as {edition}/{term}; wrong host denied; {lifecycle}", flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("cajun_checkout", type=Path)
    args = parser.parse_args()
    require(os.environ.get("AC_CWP_E2E") == "disposable-local-only", "Requires explicitly disposable DB services")
    checkout = args.cajun_checkout.resolve(strict=True)
    with tempfile.TemporaryDirectory(prefix="adult-cajun-e2e-") as scratch:
        directory = Path(scratch)
        config = prepare_issuer(checkout, directory / "cajun-private")
        try:
            prepared = php("cwp_e2e_issuer.php", ["init", config.parent, PREFIX + "PRO-MONTH", "pro-month.example.test"])
            require(prepared == {"prepared": True}, "Cajun Web licensing schema did not prepare")
            issuer_log = directory / "issuer.log"
            with server(config.parent, ISSUER_PORT, issuer_log), pro_agent_fixture("pro"):
                verify_receiver_config_refuses_http(config.parent)
                status, _ = request(ISSUER_PORT, "/api/validate.php", "127.0.0.1:18091")
                require(status == 405, f"Expected Cajun Web's real POST-only endpoint, got {status}")
                for index, (suffix, identity) in enumerate(PRODUCTS.items(), start=1):
                    verify_product(index, suffix, identity, config.parent, directory)
                verify_new_software(config.parent)
                migrated = php("cwp_e2e_issuer.php", ["billing-migration", config.parent, PREFIX + "PRO-MONTH", "pro-month.example.test"])
                require(migrated == {"migrated": True}, "Subscription access migration failed")
                print("PASS established subscription database upgrade preserves existing grants and backfills prior failed payments", flush=True)
        finally:
            config.unlink()
    print("PASS all six products using the pinned Cajun Web issuer and actual Adult Core install/runtime")


if __name__ == "__main__":
    main()
