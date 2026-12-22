"""Phase 2 verified contact discovery tests.

Deterministic fixtures only: no network, no AI.  The extraction and
parser tests run on the standard library alone; service-level tests
are skipped when pydantic/openai/httpx are unavailable locally.
Company fixtures are synthetic (``.example`` domains) shaped like
the real cases that previously returned NOT FOUND: a generic sales
inbox + phone, a contact inbox + WhatsApp, and an info inbox +
contact form, none of them naming a person.
"""

import importlib.util
import unittest

from app.company_contact_extraction import (
    EXTERNALLY_CORROBORATED,
    OFFICIAL_PUBLISHED,
    UNVERIFIED_SUGGESTION,
    ExtractedContact,
    classify_department,
    dedupe_and_rank,
    extract_contacts_from_pages,
    extract_contacts_from_text,
    has_verified_actionable_channel,
)
from app.official_website import (
    RetrievedPage,
    extract_html,
    extract_html_with_contacts,
)


def make_page(html, url, page_kind="contact"):
    title, text, links, contacts = extract_html_with_contacts(
        html.encode("utf-8"), "text/html; charset=utf-8", url
    )
    return RetrievedPage(
        url=url,
        final_url=url,
        status=200,
        title=title,
        text=text,
        links=links,
        page_kind=page_kind,
        contact_links=contacts,
    )


def by_email(contacts, email):
    return next((c for c in contacts if c.email == email), None)


class OfficialExtractionTest(unittest.TestCase):
    def testSalesInboxAndPhoneWithoutNamedPerson(self):
        page = make_page(
            """
            <html><head><title>Contacto</title></head><body>
            <h1>Contáctenos</h1>
            <p>Escríbanos a <a href="mailto:ventas@repuestos.example">
            ventas@repuestos.example</a></p>
            <p>Teléfono: <a href="tel:+18095550100">809-555-0100</a></p>
            </body></html>
            """,
            "https://repuestos.example/contacto",
        )
        contacts = extract_contacts_from_pages([page], "repuestos.example")
        sales = by_email(contacts, "ventas@repuestos.example")
        self.assertIsNotNone(sales)
        self.assertEqual(sales.contact_type, "department")
        self.assertEqual(sales.department, "sales")
        self.assertEqual(sales.verification_status, OFFICIAL_PUBLISHED)
        self.assertIsNone(sales.name)
        self.assertEqual(sales.first_name, "")
        phones = [c for c in contacts if c.phone]
        self.assertEqual(len(phones), 1)
        self.assertEqual(phones[0].phone, "+18095550100")
        self.assertEqual(phones[0].verification_status, OFFICIAL_PUBLISHED)

    def testContactInboxAndWhatsapp(self):
        page = make_page(
            """
            <html><body><h1>Contacto</h1>
            <p>Correo: contacto@iluminacion.example</p>
            <a href="https://wa.me/18095550101">WhatsApp</a>
            <a href="https://api.whatsapp.com/send?phone=18095550102">
            Escríbenos</a>
            </body></html>
            """,
            "https://iluminacion.example/contacto",
        )
        contacts = extract_contacts_from_pages([page], "iluminacion.example")
        generic = by_email(contacts, "contacto@iluminacion.example")
        self.assertIsNotNone(generic)
        self.assertEqual(generic.contact_type, "generic_corporate")
        self.assertEqual(generic.department, "generic")
        self.assertEqual(generic.verification_status, OFFICIAL_PUBLISHED)
        whatsapps = {c.whatsapp for c in contacts if c.whatsapp}
        self.assertEqual(whatsapps, {"+18095550101", "+18095550102"})
        for contact in contacts:
            if contact.whatsapp:
                self.assertEqual(contact.contact_type, "whatsapp")

    def testInfoInboxAndContactFormSearchFormRejected(self):
        page = make_page(
            """
            <html><body><h1>Kontakt</h1>
            <p><a href="mailto:info@belysning.example">info@belysning.example</a></p>
            <form action="/sok" method="get">
              <input type="search" name="q">
            </form>
            <form action="/kontakt/skicka" method="post">
              <label>Ditt meddelande</label>
              <input type="email" name="email">
              <textarea name="message"></textarea>
            </form>
            <form action="/newsletter/subscribe" method="post">
              <input type="email" name="email">
            </form>
            </body></html>
            """,
            "https://belysning.example/kontakt",
        )
        contacts = extract_contacts_from_pages([page], "belysning.example")
        info = by_email(contacts, "info@belysning.example")
        self.assertIsNotNone(info)
        self.assertEqual(info.contact_type, "generic_corporate")
        forms = [c for c in contacts if c.contact_type == "contact_form"]
        self.assertEqual(len(forms), 1)
        self.assertEqual(
            forms[0].contact_form_url,
            "https://belysning.example/kontakt/skicka",
        )
        self.assertEqual(forms[0].verification_status, OFFICIAL_PUBLISHED)

    def testJsonLdContactPointAndPerson(self):
        page = make_page(
            """
            <html><head><script type="application/ld+json">
            {"@type": "Organization", "name": "Acme Repuestos",
             "contactPoint": {"@type": "ContactPoint",
               "contactType": "purchasing",
               "email": "compras@acme.example",
               "telephone": "+1 809 555 0103"},
             "employee": {"@type": "Person", "name": "Ana Pérez",
               "jobTitle": "Gerente de Operaciones",
               "email": "ana.perez@acme.example"}}
            </script></head>
            <body><p>Acme Repuestos, Santo Domingo.</p></body></html>
            """,
            "https://acme.example/",
            page_kind="homepage",
        )
        contacts = extract_contacts_from_pages([page], "acme.example")
        purchasing = by_email(contacts, "compras@acme.example")
        self.assertIsNotNone(purchasing)
        self.assertEqual(purchasing.department, "purchasing")
        self.assertEqual(purchasing.contact_type, "department")
        ana = by_email(contacts, "ana.perez@acme.example")
        self.assertIsNotNone(ana)
        self.assertEqual(ana.contact_type, "named_person")
        self.assertEqual(ana.name, "Ana Pérez")
        self.assertEqual(ana.department, "operations")
        self.assertEqual(ana.verification_status, OFFICIAL_PUBLISHED)

    def testMultilingualDepartmentsAndRanking(self):
        page = make_page(
            """
            <html><body>
            <a href="mailto:info@multi.example">info</a>
            <a href="mailto:ventas@multi.example">ventas</a>
            <a href="mailto:gerencia@multi.example">gerencia</a>
            <a href="mailto:logistica@multi.example">logística</a>
            <a href="mailto:inkop@multi.example">inköp</a>
            <a href="mailto:inventario@multi.example">inventario</a>
            <a href="mailto:forsaljning@multi.example">försäljning</a>
            <a href="mailto:kundservice@multi.example">kundservice</a>
            </body></html>
            """,
            "https://multi.example/contacto",
        )
        contacts = extract_contacts_from_pages([page], "multi.example")
        departments = [c.department for c in contacts if c.email]
        self.assertEqual(
            departments,
            [
                "inventory_warehouse",
                "purchasing",
                "logistics",
                "management",
                "sales",
                "sales",
                "support",
                "generic",
            ],
        )
        self.assertEqual(classify_department("Lagerchef"), "inventory_warehouse")
        self.assertEqual(classify_department("Warehouse Manager"),
                         "inventory_warehouse")
        self.assertEqual(classify_department("Gerente de Compras"),
                         "purchasing")

    def testDedupeEmailAndPhoneWhatsappSameNumber(self):
        page = make_page(
            """
            <html><body>
            <a href="mailto:ventas@dup.example">ventas@dup.example</a>
            <p>También ventas@dup.example y teléfono +1 809 555 0104</p>
            <a href="tel:+18095550104">Llamar</a>
            <a href="https://wa.me/18095550104">WhatsApp</a>
            </body></html>
            """,
            "https://dup.example/contacto",
        )
        contacts = extract_contacts_from_pages([page], "dup.example")
        emails = [c for c in contacts if c.email == "ventas@dup.example"]
        self.assertEqual(len(emails), 1)
        numbered = [
            c for c in contacts
            if c.phone == "+18095550104" or c.whatsapp == "+18095550104"
        ]
        self.assertEqual(len(numbered), 1)
        self.assertEqual(numbered[0].phone, "+18095550104")
        self.assertEqual(numbered[0].whatsapp, "+18095550104")

    def testUnrelatedEmailRejectedMismatchedDepartmentUnverified(self):
        page = make_page(
            """
            <html><body>
            <p>Web diseñada por hola@agencia-otra.example</p>
            <p>Aliado: info@socio.example</p>
            <a href="mailto:compras@grupo.example">Compras del grupo</a>
            <a href="mailto:ventas@acme.example">Ventas</a>
            </body></html>
            """,
            "https://acme.example/contacto",
        )
        contacts = extract_contacts_from_pages([page], "acme.example")
        emails = {c.email for c in contacts if c.email}
        self.assertNotIn("hola@agencia-otra.example", emails)
        self.assertNotIn("info@socio.example", emails)
        group = by_email(contacts, "compras@grupo.example")
        self.assertIsNotNone(group)
        self.assertEqual(group.verification_status, UNVERIFIED_SUGGESTION)
        sales = by_email(contacts, "ventas@acme.example")
        self.assertEqual(sales.verification_status, OFFICIAL_PUBLISHED)

    def testNamedPersonWithoutEmailNeverGuessesAddress(self):
        page = make_page(
            """
            <html><body>
            <p>Ana Pérez – Gerente de Operaciones</p>
            <p>Luis Gómez | Jefe de Almacén</p>
            <p>Contacto general: info@acme.example</p>
            </body></html>
            """,
            "https://acme.example/nosotros",
            page_kind="about",
        )
        contacts = extract_contacts_from_pages([page], "acme.example")
        ana = next(c for c in contacts if c.name == "Ana Pérez")
        self.assertEqual(ana.contact_type, "named_person")
        self.assertEqual(ana.department, "operations")
        self.assertIsNone(ana.email)
        luis = next(c for c in contacts if c.name == "Luis Gómez")
        self.assertEqual(luis.department, "inventory_warehouse")
        self.assertIsNone(luis.email)
        for contact in contacts:
            if contact.email:
                self.assertEqual(contact.email, "info@acme.example")

    def testTextPhoneNeedsContextAndDatesRejected(self):
        page = make_page(
            """
            <html><body>
            <p>Publicado el 2026-12-22. Precio 1 299 00.</p>
            <p>Teléfono de la oficina: 809-555-0105</p>
            </body></html>
            """,
            "https://acme.example/contacto",
        )
        contacts = extract_contacts_from_pages([page], "acme.example")
        phones = {c.phone for c in contacts if c.phone}
        self.assertEqual(phones, {"8095550105"})

    def testWhatsappSchemeAndApiLinksCapturedByParser(self):
        _title, _text, _links, contacts = extract_html_with_contacts(
            b"""
            <a href="whatsapp://send?phone=18095550106">WA</a>
            <a href="mailto:info@acme.example?subject=Hola">Mail</a>
            <a href="tel:+46-8-555-0107">Ring</a>
            """,
            "text/html",
            "https://acme.example/kontakt",
        )
        kinds = {(c.kind, c.value) for c in contacts}
        self.assertIn(("whatsapp", "+18095550106"), kinds)
        self.assertIn(("email", "info@acme.example"), kinds)
        self.assertIn(("phone", "+46-8-555-0107"), kinds)

    def testExtractHtmlKeepsThreeTupleContract(self):
        result = extract_html(
            b"<html><head><title>Acme</title></head>"
            b"<body><p>Hola</p><a href='/contacto'>Contacto</a></body></html>",
            "text/html",
            "https://acme.example/",
        )
        self.assertEqual(len(result), 3)
        title, _text, links = result
        self.assertEqual(title, "Acme")
        self.assertEqual(links[0].url, "https://acme.example/contacto")

    def testExternalTextOnlyCompanyDomainEmailsCorroborated(self):
        contacts = extract_contacts_from_text(
            "Escriba a ventas@acme.example o a info@directorio.example",
            "https://directorio.example/acme",
            "acme.example",
            verification_status=EXTERNALLY_CORROBORATED,
        )
        emails = {c.email for c in contacts if c.email}
        self.assertEqual(emails, {"ventas@acme.example"})
        self.assertEqual(
            contacts[0].verification_status, EXTERNALLY_CORROBORATED
        )



class OfficialCompletenessTest(unittest.TestCase):
    """Phase 2 correction: published channels are not dropped
    for a free-mail domain, a neighbouring WhatsApp word, or
    adjacency in a contact list."""

    def testFreeMailMailtoAndContactListOfficialReduced(self):
        page = make_page(
            """
            <html><body><h1>Contacto</h1>
            <p><a href="mailto:empresaonline@gmail.com">
            empresaonline@gmail.com</a></p>
            <ul>
              <li>809-555-0100</li>
              <li>809-555-0101</li>
              <li>victor.apellido@hotmail.com</li>
            </ul>
            </body></html>
            """,
            "https://empresa.example/contacto",
        )
        contacts = extract_contacts_from_pages(
            [page], "empresa.example"
        )
        gmail = by_email(contacts, "empresaonline@gmail.com")
        self.assertIsNotNone(gmail)
        self.assertEqual(
            gmail.verification_status, OFFICIAL_PUBLISHED
        )
        self.assertLess(gmail.confidence_score, 95)
        self.assertEqual(
            gmail.channel_provenance["email"][
                "verification_status"
            ],
            OFFICIAL_PUBLISHED,
        )
        self.assertTrue(has_verified_actionable_channel(gmail))
        hotmail = by_email(
            contacts, "victor.apellido@hotmail.com"
        )
        self.assertIsNotNone(hotmail)
        self.assertEqual(
            hotmail.verification_status, OFFICIAL_PUBLISHED
        )
        self.assertLess(hotmail.confidence_score, 88)
        # The person's name is not inferred from the localpart.
        self.assertIsNone(hotmail.name)

    def testJsonLdFreeMailOfficialReducedPersonProvenance(self):
        page = make_page(
            """
            <html><head><script type="application/ld+json">
            {"@type": "Organization", "name": "Empresa",
             "email": "empresa@hotmail.com",
             "telephone": ["809-555-0100", "809-555-0101"],
             "employee": {"@type": "Person", "name": "Ana Pérez",
               "jobTitle": "Gerente de Operaciones",
               "email": "ana.perez@gmail.com"}}
            </script></head><body><p>Empresa.</p></body></html>
            """,
            "https://empresa.example/",
            page_kind="homepage",
        )
        contacts = extract_contacts_from_pages(
            [page], "empresa.example"
        )
        org = by_email(contacts, "empresa@hotmail.com")
        self.assertIsNotNone(org)
        self.assertEqual(org.verification_status, OFFICIAL_PUBLISHED)
        self.assertLess(org.confidence_score, 95)
        ana = by_email(contacts, "ana.perez@gmail.com")
        self.assertIsNotNone(ana)
        self.assertEqual(ana.name, "Ana Pérez")
        self.assertEqual(
            ana.channel_provenance["email"]["verification_status"],
            OFFICIAL_PUBLISHED,
        )
        self.assertLess(
            ana.channel_provenance["email"]["confidence_score"],
            ana.channel_provenance["name"]["confidence_score"],
        )
        phones = {c.phone for c in contacts if c.phone}
        self.assertEqual(phones, {"8095550100", "8095550101"})

    def testLooseForeignEmailRetainedUnverifiedThirdPartyOut(self):
        page = make_page(
            """
            <html><body>
            <p>En una entrevista se cita a autora@hotmail.com
            como referencia del sector durante una conversación
            larga sobre la historia de la empresa y sus inicios
            en el mercado local hace ya varias décadas atrás.</p>
            <p>Web diseñada por
            <a href="mailto:hola@agencia.example">
            hola@agencia.example</a></p>
            <p>Nuestro aliado: info@socio.example</p>
            </body></html>
            """,
            "https://empresa.example/nosotros",
            page_kind="about",
        )
        contacts = extract_contacts_from_pages(
            [page], "empresa.example"
        )
        loose = by_email(contacts, "autora@hotmail.com")
        self.assertIsNotNone(loose)
        self.assertEqual(
            loose.verification_status, UNVERIFIED_SUGGESTION
        )
        self.assertFalse(has_verified_actionable_channel(loose))
        emails = {c.email for c in contacts if c.email}
        self.assertNotIn("hola@agencia.example", emails)
        self.assertNotIn("info@socio.example", emails)

    def testEncodedPublishedEmailsDecoded(self):
        # Cloudflare XOR encoding for ventas@gmail.com.
        raw = b"ventas@gmail.com"
        key = 0x2A
        cfemail = bytes(
            [key] + [byte ^ key for byte in raw]
        ).hex()
        page = make_page(
            f"""
            <html><body><h1>Contacto</h1>
            <p>compras [at] empresa [dot] example</p>
            <p>logistica arroba gmail punto com</p>
            <p>info @ empresa . example</p>
            <p>soporte&#64;empresa.example</p>
            <p><a href="mailto:gerencia%40empresa.example">
            Gerencia</a></p>
            <p>Correo: <a href="/cdn-cgi/l/email-protection#{cfemail}"
            data-cfemail="{cfemail}">[email protected]</a></p>
            </body></html>
            """,
            "https://empresa.example/contacto",
        )
        contacts = extract_contacts_from_pages(
            [page], "empresa.example"
        )
        emails = {c.email for c in contacts if c.email}
        self.assertTrue({
            "compras@empresa.example",
            "logistica@gmail.com",
            "info@empresa.example",
            "soporte@empresa.example",
            "gerencia@empresa.example",
            "ventas@gmail.com",
        } <= emails)
        ventas = by_email(contacts, "ventas@gmail.com")
        self.assertEqual(
            ventas.verification_status, OFFICIAL_PUBLISHED
        )
        self.assertLess(ventas.confidence_score, 95)

    def testWhatsappLabelOwnSegmentOnly(self):
        page = make_page(
            """
            <html><body>
            <p>Telefono: 809-555-0100 Whatsapp: 809-555-0101
            Telefono: 809-555-0102</p>
            <p>Telefono: <a href="tel:+18095550103">
            809-555-0103</a> Whatsapp:
            <a href="https://wa.me/18095550104">809-555-0104</a>
            Telefono: <a href="tel:+18095550105">
            809-555-0105</a></p>
            </body></html>
            """,
            "https://empresa.example/contacto",
        )
        contacts = extract_contacts_from_pages(
            [page], "empresa.example"
        )
        whatsapps = {c.whatsapp for c in contacts if c.whatsapp}
        self.assertEqual(
            whatsapps, {"8095550101", "+18095550104"}
        )
        phones = {c.phone for c in contacts if c.phone}
        self.assertEqual(phones, {
            "8095550100", "8095550102",
            "+18095550103", "+18095550105",
        })
        # A WhatsApp word in a neighbouring segment never
        # classifies this segment's number.
        heading_page = make_page(
            "<p>WhatsApp</p><p>809-555-0106</p>",
            "https://empresa.example/contacto",
        )
        heading_contacts = extract_contacts_from_pages(
            [heading_page], "empresa.example"
        )
        self.assertEqual(
            {c.whatsapp for c in heading_contacts if c.whatsapp},
            set(),
        )
        self.assertEqual(
            {c.phone for c in heading_contacts if c.phone},
            {"8095550106"},
        )

    def testWhatsappShortLinksUseAnchorNumber(self):
        page = make_page(
            """
            <html><body>
            <p>Telefono: 809-555-0100</p>
            <p><a href="https://wa.link/abc123">809-555-0101</a></p>
            <p><a href="https://chat.whatsapp.com/AbCdEf">
            809-555-0102</a></p>
            <p><a href="https://chat.whatsapp.com/send?phone=18095550103">
            Escríbenos</a></p>
            <p><a href="https://wa.link/xyz789">WhatsApp</a></p>
            <p><a href="https://wa.me.evil.example/18095550104">
            809-555-0104</a></p>
            </body></html>
            """,
            "https://empresa.example/contactos",
        )
        contacts = extract_contacts_from_pages(
            [page], "empresa.example"
        )
        whatsapps = {c.whatsapp for c in contacts if c.whatsapp}
        self.assertEqual(whatsapps, {
            "8095550101", "8095550102", "+18095550103",
        })
        # The wa.link anchor number is WhatsApp only, not also
        # a voice phone from its page-text echo.
        wa_only = next(
            c for c in contacts if c.whatsapp == "8095550101"
        )
        self.assertIsNone(wa_only.phone)
        phones = {c.phone for c in contacts if c.phone}
        self.assertIn("8095550100", phones)
        self.assertNotIn("8095550101", phones)

    def testAdjacentPhonesNotMergedMultipleKept(self):
        page = make_page(
            """
            <html><body><h1>Contacto</h1>
            <p>809-555-0100
            809-555-0101</p>
            <p>809-555-0102 / 809-555-0103; 809-555-0104
            809-555-0105</p>
            <p>+1 809 555 0106 +34 612 345 678</p>
            </body></html>
            """,
            "https://empresa.example/contacto",
        )
        contacts = extract_contacts_from_pages(
            [page], "empresa.example"
        )
        phones = {c.phone for c in contacts if c.phone}
        self.assertEqual(phones, {
            "8095550100", "8095550101", "8095550102",
            "8095550103", "8095550104", "8095550105",
            "+18095550106", "+34612345678",
        })
        # The same shape buried in long prose is not a phone.
        prose_page = make_page(
            "<p>El codigo interno de referencia del catalogo "
            "impreso durante la temporada pasada era el "
            "809-555-0199 segun el archivo historico de la "
            "empresa y sus sucursales en la region.</p>",
            "https://empresa.example/nosotros",
            page_kind="about",
        )
        prose_contacts = extract_contacts_from_pages(
            [prose_page], "empresa.example"
        )
        self.assertEqual(
            [c.phone for c in prose_contacts if c.phone], []
        )

    def testTelLinkNeverWhatsappFromNearbyWord(self):
        page = make_page(
            """
            <html><body>
            <p>Whatsapp: <a href="tel:+18095550100">
            809-555-0100</a></p>
            <p>Telefono / Whatsapp: 809-555-0101</p>
            </body></html>
            """,
            "https://empresa.example/contacto",
        )
        contacts = extract_contacts_from_pages(
            [page], "empresa.example"
        )
        tel = next(
            c for c in contacts if c.phone == "+18095550100"
        )
        self.assertIsNone(tel.whatsapp)
        both = next(
            c for c in contacts if c.phone == "8095550101"
        )
        self.assertEqual(both.whatsapp, "8095550101")

    def testDepartmentFromOwnSegmentOnly(self):
        page = make_page(
            """
            <html><body>
            <p>Compras: Telefono: 809-555-0100
            Ventas: Telefono: 809-555-0101</p>
            <p>Compras: info@empresa.example
            Ventas: contacto@empresa.example</p>
            </body></html>
            """,
            "https://empresa.example/contacto",
        )
        contacts = extract_contacts_from_pages(
            [page], "empresa.example"
        )
        by_phone = {c.phone: c.department for c in contacts if c.phone}
        self.assertEqual(by_phone["8095550100"], "purchasing")
        self.assertEqual(by_phone["8095550101"], "sales")
        self.assertEqual(
            by_email(contacts, "info@empresa.example").department,
            "purchasing",
        )
        self.assertEqual(
            by_email(
                contacts, "contacto@empresa.example"
            ).department,
            "sales",
        )

    def testExternalFreeMailStillRejected(self):
        contacts = extract_contacts_from_text(
            "Escriba a empresa@gmail.com o ventas@empresa.example",
            "https://directorio.example/empresa",
            "empresa.example",
            verification_status=EXTERNALLY_CORROBORATED,
        )
        emails = {c.email for c in contacts if c.email}
        self.assertEqual(emails, {"ventas@empresa.example"})


class ChannelProvenanceMergeTest(unittest.TestCase):
    def testOfficialEmailDoesNotVerifyUnverifiedPhone(self):
        official = ExtractedContact(
            contact_type="department", department="sales",
            email="ventas@acme.example",
            source_url="https://acme.example/contacto",
            source_type="COMPANY_WEBSITE",
            verification_status=OFFICIAL_PUBLISHED,
            confidence_score=95, relevance_score=58,
        )
        weak = ExtractedContact(
            contact_type="department", department="sales",
            email="ventas@acme.example",
            phone="+18095550100",
            job_title="Gerente de Ventas",
            source_url="https://directorio.example/acme",
            source_type="WEB",
            verification_status=UNVERIFIED_SUGGESTION,
            confidence_score=40, relevance_score=58,
            channel_provenance={
                "email": {
                    "verification_status": UNVERIFIED_SUGGESTION,
                    "source_url": "https://directorio.example/acme",
                    "source_type": "WEB",
                    "confidence_score": 40,
                },
                "phone": {
                    "verification_status": UNVERIFIED_SUGGESTION,
                    "source_url": "https://directorio.example/acme",
                    "source_type": "WEB",
                    "confidence_score": 40,
                },
                "job_title": {
                    "verification_status": UNVERIFIED_SUGGESTION,
                    "source_url": "https://directorio.example/acme",
                    "source_type": "WEB",
                    "confidence_score": 40,
                },
            },
        )
        merged = dedupe_and_rank([official, weak])
        self.assertEqual(len(merged), 1)
        contact = merged[0]
        self.assertEqual(contact.verification_status, OFFICIAL_PUBLISHED)
        self.assertEqual(
            contact.source_url, "https://acme.example/contacto"
        )
        self.assertEqual(
            contact.channel_provenance["email"]["verification_status"],
            OFFICIAL_PUBLISHED,
        )
        self.assertEqual(
            contact.channel_provenance["phone"]["verification_status"],
            UNVERIFIED_SUGGESTION,
        )
        self.assertEqual(
            contact.channel_provenance["phone"]["source_url"],
            "https://directorio.example/acme",
        )
        self.assertEqual(
            contact.channel_provenance["job_title"]["verification_status"],
            UNVERIFIED_SUGGESTION,
        )


    def testVerifiedIdentityAloneIsNotActionable(self):
        entry = lambda status, url: {
            "verification_status": status,
            "source_url": url,
            "source_type": "COMPANY_WEBSITE",
            "confidence_score": 90,
        }
        contact = ExtractedContact(
            contact_type="named_person",
            name="Ana Ruiz", first_name="Ana",
            last_name="Ruiz",
            job_title="Purchasing Manager",
            email="ana@acme.example",
            phone="+18095550100",
            linkedin_url="https://www.linkedin.com/in/ana-ruiz",
            source_url="https://acme.example/equipo",
            verification_status=OFFICIAL_PUBLISHED,
            confidence_score=95, relevance_score=99,
            channel_provenance={
                "name": entry(
                    OFFICIAL_PUBLISHED,
                    "https://acme.example/equipo",
                ),
                "job_title": entry(
                    OFFICIAL_PUBLISHED,
                    "https://acme.example/equipo",
                ),
                "linkedin_url": entry(
                    EXTERNALLY_CORROBORATED,
                    "https://www.linkedin.com/in/ana-ruiz",
                ),
                "email": entry(
                    UNVERIFIED_SUGGESTION,
                    "https://directorio.example/ana",
                ),
                "phone": entry(
                    UNVERIFIED_SUGGESTION,
                    "https://directorio.example/ana",
                ),
            },
        )
        self.assertFalse(
            has_verified_actionable_channel(contact)
        )
        # A verified contact form alone is actionable.
        contact.contact_form_url = (
            "https://acme.example/contacto"
        )
        contact.channel_provenance["contact_form_url"] = (
            entry(
                OFFICIAL_PUBLISHED,
                "https://acme.example/contacto",
            )
        )
        self.assertTrue(
            has_verified_actionable_channel(contact)
        )

    def testNameProvenanceOnlyForRetainedName(self):
        ana = ExtractedContact(
            contact_type="named_person",
            name="Ana Ruiz", first_name="Ana",
            last_name="Ruiz",
            email="ana@acme.example",
            source_url="https://acme.example/equipo",
            verification_status=OFFICIAL_PUBLISHED,
            confidence_score=95, relevance_score=80,
            channel_provenance={
                "name": {
                    "verification_status": OFFICIAL_PUBLISHED,
                    "source_url": "https://acme.example/equipo",
                    "source_type": "COMPANY_WEBSITE",
                    "confidence_score": 95,
                },
                "email": {
                    "verification_status":
                        UNVERIFIED_SUGGESTION,
                    "source_url":
                        "https://directorio.example/ana",
                    "source_type": "WEB",
                    "confidence_score": 40,
                },
            },
        )
        carlos = ExtractedContact(
            contact_type="named_person",
            name="Carlos Diaz", first_name="Carlos",
            last_name="Diaz",
            email="ana@acme.example",
            source_url="https://acme.example/equipo2",
            verification_status=OFFICIAL_PUBLISHED,
            confidence_score=95, relevance_score=80,
            channel_provenance={
                "name": {
                    "verification_status": OFFICIAL_PUBLISHED,
                    "source_url":
                        "https://acme.example/equipo2",
                    "source_type": "COMPANY_WEBSITE",
                    "confidence_score": 95,
                },
            },
        )
        merged = dedupe_and_rank([ana, carlos])
        self.assertEqual(len(merged), 1)
        contact = merged[0]
        self.assertEqual(contact.name, "Ana Ruiz")
        self.assertEqual(contact.first_name, "Ana")
        self.assertEqual(contact.last_name, "Ruiz")
        self.assertEqual(
            contact.channel_provenance["name"]["source_url"],
            "https://acme.example/equipo",
        )
        self.assertFalse(
            has_verified_actionable_channel(contact)
        )



class DedupeIntegrityTest(unittest.TestCase):
    def _contact(self, **overrides):
        values = dict(
            contact_type="department", department="sales",
            source_url="https://acme.example/contacto",
            source_type="COMPANY_WEBSITE",
            verification_status=OFFICIAL_PUBLISHED,
            confidence_score=90, relevance_score=58,
        )
        values.update(overrides)
        return ExtractedContact(**values)

    def testDistinctInternationalSuffixesAreNotMerged(self):
        # +1 809 555 0100 and +34 809 555 0100 share the
        # national suffix but are different numbers.
        merged = dedupe_and_rank([
            self._contact(phone="+18095550100"),
            self._contact(phone="+348095550100"),
            self._contact(whatsapp="+18095550100"),
        ])
        self.assertEqual(len(merged), 2)
        numbers = sorted(
            (c.phone or "") + "/" + (c.whatsapp or "")
            for c in merged
        )
        self.assertIn("+348095550100/", numbers)
        self.assertIn("+18095550100/+18095550100", numbers)

    def testNationalAndInternationalFormsStillMerge(self):
        merged = dedupe_and_rank([
            self._contact(phone="809-555-0100"),
            self._contact(whatsapp="+18095550100"),
            self._contact(phone="070-123 45 67"),
            self._contact(whatsapp="+46701234567"),
        ])
        self.assertEqual(len(merged), 2)

    def testMultipleChannelsOfSamePersonArePreserved(self):
        merged = dedupe_and_rank([
            self._contact(
                contact_type="named_person", name="Ana Ruiz",
                email="ana@acme.example",
                phone="+18095550100",
            ),
            self._contact(
                contact_type="named_person", name="Ana Ruiz",
                email="ana.ruiz@acme.example",
                phone="+18095550100",
            ),
            self._contact(
                contact_type="named_person", name="Ana Ruiz",
                email="ana@acme.example",
                phone="+18095550200",
            ),
        ])
        self.assertEqual(len(merged), 3)
        self.assertEqual(
            sorted(c.email for c in merged),
            [
                "ana.ruiz@acme.example",
                "ana@acme.example",
                "ana@acme.example",
            ],
        )
        self.assertEqual(
            sorted(c.phone for c in merged),
            [
                "+18095550100",
                "+18095550100",
                "+18095550200",
            ],
        )
        for contact in merged:
            self.assertEqual(
                contact.channel_provenance["email"]
                ["verification_status"],
                OFFICIAL_PUBLISHED,
            )
            self.assertEqual(
                contact.channel_provenance["phone"]
                ["verification_status"],
                OFFICIAL_PUBLISHED,
            )


_HAS_SERVICE_DEPS = all(
    importlib.util.find_spec(name) is not None
    for name in ("pydantic", "openai", "httpx")
)


@unittest.skipUnless(_HAS_SERVICE_DEPS, "pydantic/openai/httpx unavailable")
class ContactServiceDiscoveryTest(unittest.IsolatedAsyncioTestCase):
    def _fakes(self, page):
        from app.official_website import RetrievalResult
        from app.providers.base import AIStructuredResult
        from app.schemas import (
            CompanyContactAnalysis,
            CompanyContactCandidate,
        )
        from app.search.base import SearchResult

        class FakeRetriever:
            def __init__(self):
                self.calls = []

            async def retrieve(self, website=None, domain=None,
                               timeout_seconds=None,
                               execution_profile="sync", **kwargs):
                self.calls.append(("retrieve", website, domain,
                                   execution_profile))
                return RetrievalResult(
                    start_url="https://acme.example/", pages=(page,)
                )

            async def retrieve_url(self, url, timeout_seconds=None,
                                   execution_profile="sync",
                                   discover_related=True, **kwargs):
                self.calls.append(("retrieve_url", url, discover_related))
                return RetrievalResult(start_url=url, pages=(page,))

        class FakeSearch:
            async def search_companies(self, query, limit=8, **kwargs):
                return [SearchResult(
                    title="Ana Pérez - Gerente de Operaciones",
                    url="https://www.linkedin.com/in/ana-perez",
                    snippet="Ana Pérez, Gerente de Operaciones en Acme. "
                            "ana.perez@acme.example",
                )]

        class FakeAI:
            async def generate_structured(self, instructions, user_input,
                                          response_model, **kwargs):
                return AIStructuredResult(
                    data=CompanyContactAnalysis(contacts=[
                        CompanyContactCandidate(
                            first_name="Ana",
                            last_name="Pérez",
                            job_title="Gerente de Operaciones",
                            # Verbatim in the snippet: kept.
                            email="ana.perez@acme.example",
                            # Not in the snippet: guessed, dropped.
                            phone="+18095559999",
                            source_index=0,
                            relevance_score=88,
                        ),
                    ]),
                    model="test-model",
                )

        return FakeRetriever(), FakeSearch(), FakeAI()

    async def testOfficialGenericPlusExternalNamedSupplement(self):
        from app.company_contact_service import CompanyContactService
        from app.schemas import CompanyContactSearchRequest

        page = make_page(
            """
            <html><body>
            <a href="mailto:ventas@acme.example">ventas@acme.example</a>
            </body></html>
            """,
            "https://acme.example/contacto",
        )
        retriever, search, ai = self._fakes(page)
        service = CompanyContactService(
            retriever=retriever, search_provider=search, ai_provider=ai
        )
        response = await service.find_contacts(CompanyContactSearchRequest(
            name="Acme", website="https://acme.example",
            domain="acme.example", language="es",
        ))
        self.assertEqual(response.outcome, "COMPLETED")
        sales = next(
            c for c in response.contacts if c.email == "ventas@acme.example"
        )
        self.assertEqual(sales.verification_status, OFFICIAL_PUBLISHED)
        self.assertEqual(sales.first_name, "")
        self.assertEqual(sales.contact_type, "department")
        ana = next(c for c in response.contacts if c.name == "Ana Pérez")
        self.assertEqual(ana.email, "ana.perez@acme.example")
        self.assertIsNone(ana.phone)  # guessed phone dropped
        # Exact company-domain email + company named in the
        # same snippet is genuine external corroboration.
        self.assertEqual(ana.verification_status, EXTERNALLY_CORROBORATED)
        self.assertTrue(response.diagnostics["ai_used"])
        self.assertGreaterEqual(
            response.diagnostics["rejected_external_fields"], 1
        )
        self.assertTrue(all(c.discovered_at for c in response.contacts))
        self.assertTrue(response.contacts[0].is_primary)

    async def testEvidenceUrlsFetchedDirectlyWithoutRediscovery(self):
        from app.company_contact_service import CompanyContactService
        from app.schemas import CompanyContactSearchRequest

        page = make_page(
            "<html><body><p>info@acme.example</p>"
            "<p>Telefono: 809-555-0100</p></body></html>",
            "https://acme.example/contacto",
        )
        retriever, search, ai = self._fakes(page)
        service = CompanyContactService(
            retriever=retriever, search_provider=search, ai_provider=ai
        )
        response = await service.find_contacts(CompanyContactSearchRequest(
            name="Acme", website="https://acme.example",
            domain="acme.example",
            evidence_urls=[
                "https://acme.example/contacto",
                "https://directorio.example/acme",
            ],
        ))
        self.assertEqual(response.outcome, "COMPLETED")
        self.assertIn(
            ("retrieve_url", "https://acme.example/contacto", False),
            retriever.calls,
        )
        # Email + phone already evidenced: no rediscovery.
        self.assertFalse(any(
            call[0] == "retrieve" for call in retriever.calls
        ))
        self.assertFalse(
            response.diagnostics["contact_page_discovery"]
        )
        self.assertEqual(
            response.diagnostics["official_missing_channels"], []
        )
        self.assertEqual(response.diagnostics["evidence_urls_official"], 1)
        self.assertEqual(response.diagnostics["evidence_urls_ignored"], 1)

    async def testPhoneOnlyEvidenceStillDiscoversEmail(self):
        from app.company_contact_service import CompanyContactService
        from app.official_website import RetrievalResult
        from app.schemas import CompanyContactSearchRequest

        evidence_page = make_page(
            "<html><body><p>Telefono: 809-555-0100</p>"
            "</body></html>",
            "https://acme.example/",
            page_kind="homepage",
        )
        contact_page = make_page(
            "<html><body><p>empresaonline@gmail.com</p>"
            "<p>Telefono: 809-555-0100</p></body></html>",
            "https://acme.example/contacto",
        )

        class Retriever:
            def __init__(self):
                self.calls = []

            async def retrieve_url(self, url, **kwargs):
                self.calls.append(
                    ("retrieve_url", url, kwargs.get("timeout_seconds"))
                )
                return RetrievalResult(
                    start_url=url, pages=(evidence_page,)
                )

            async def retrieve(self, **kwargs):
                self.calls.append(
                    ("retrieve", kwargs.get("timeout_seconds"))
                )
                return RetrievalResult(
                    start_url="https://acme.example/",
                    pages=(contact_page,),
                )

        class Search:
            async def search_companies(self, query, limit=8, **kwargs):
                return []

        retriever = Retriever()
        service = CompanyContactService(
            retriever=retriever, search_provider=Search(),
            ai_provider=object(),
        )
        response = await service.find_contacts(
            CompanyContactSearchRequest(
                name="Acme", website="https://acme.example",
                domain="acme.example",
                evidence_urls=["https://acme.example/"],
            )
        )
        self.assertEqual(response.outcome, "COMPLETED")
        self.assertIn(
            "empresaonline@gmail.com",
            [c.email for c in response.contacts],
        )
        gmail = next(
            c for c in response.contacts
            if c.email == "empresaonline@gmail.com"
        )
        self.assertEqual(
            gmail.verification_status, OFFICIAL_PUBLISHED
        )
        self.assertLess(gmail.confidence_score, 95)
        self.assertTrue(
            response.diagnostics["contact_page_discovery"]
        )
        self.assertEqual(
            response.diagnostics[
                "contact_discovery_missing_channels"
            ],
            ["email"],
        )
        # Discovery stays inside the shared official deadline.
        retrieve_timeout = next(
            call[1] for call in retriever.calls
            if call[0] == "retrieve"
        )
        self.assertLessEqual(retrieve_timeout, 30.0)
        self.assertGreater(retrieve_timeout, 0)

    async def testEmailOnlyEvidenceStillDiscoversPhone(self):
        from app.company_contact_service import CompanyContactService
        from app.official_website import RetrievalResult
        from app.schemas import CompanyContactSearchRequest

        evidence_page = make_page(
            "<html><body><p>info@acme.example</p></body></html>",
            "https://acme.example/",
            page_kind="homepage",
        )
        contact_page = make_page(
            "<html><body><p>Whatsapp: 809-555-0101</p>"
            "</body></html>",
            "https://acme.example/contacto",
        )

        class Retriever:
            async def retrieve_url(self, url, **kwargs):
                return RetrievalResult(
                    start_url=url, pages=(evidence_page,)
                )

            async def retrieve(self, **kwargs):
                return RetrievalResult(
                    start_url="https://acme.example/",
                    pages=(contact_page,),
                )

        class Search:
            async def search_companies(self, query, limit=8, **kwargs):
                return []

        service = CompanyContactService(
            retriever=Retriever(), search_provider=Search(),
            ai_provider=object(),
        )
        response = await service.find_contacts(
            CompanyContactSearchRequest(
                name="Acme", website="https://acme.example",
                domain="acme.example",
                evidence_urls=["https://acme.example/"],
            )
        )
        self.assertEqual(response.outcome, "COMPLETED")
        self.assertIn(
            "8095550101",
            [c.whatsapp for c in response.contacts],
        )
        self.assertEqual(
            response.diagnostics[
                "contact_discovery_missing_channels"
            ],
            ["phone_or_whatsapp"],
        )

    async def testDiscoveryFailurePreservesPartialPhone(self):
        from app.company_contact_service import CompanyContactService
        from app.official_website import RetrievalResult
        from app.schemas import CompanyContactSearchRequest

        evidence_page = make_page(
            "<html><body><p>Telefono: 809-555-0100</p>"
            "</body></html>",
            "https://acme.example/",
            page_kind="homepage",
        )

        class Retriever:
            async def retrieve_url(self, url, **kwargs):
                return RetrievalResult(
                    start_url=url, pages=(evidence_page,)
                )

            async def retrieve(self, **kwargs):
                raise RuntimeError("boom")

        class Search:
            async def search_companies(self, query, limit=8, **kwargs):
                return []

        service = CompanyContactService(
            retriever=Retriever(), search_provider=Search(),
            ai_provider=object(),
        )
        response = await service.find_contacts(
            CompanyContactSearchRequest(
                name="Acme", website="https://acme.example",
                domain="acme.example",
                evidence_urls=["https://acme.example/"],
            )
        )
        self.assertEqual(response.outcome, "COMPLETED")
        self.assertIn(
            "8095550100", [c.phone for c in response.contacts]
        )
        self.assertTrue(
            response.diagnostics["contact_page_discovery"]
        )
        self.assertEqual(
            response.diagnostics["official_missing_channels"],
            ["email"],
        )
        self.assertFalse(response.diagnostics["retryable"])

    async def testHomepageEvidenceWithoutContactsDiscoversContactPage(self):
        from app.company_contact_service import CompanyContactService
        from app.official_website import RetrievalResult
        from app.schemas import CompanyContactSearchRequest
        from app.search.base import SearchResult

        home = make_page(
            "<html><body><p>Acme distribuye repuestos.</p></body></html>",
            "https://acme.example/",
            page_kind="home",
        )
        contact_page = make_page(
            '<html><body><a href="mailto:ventas@acme.example">'
            "ventas@acme.example</a></body></html>",
            "https://acme.example/contacto",
        )

        class Retriever:
            def __init__(self):
                self.calls = []

            async def retrieve_url(self, url, **kwargs):
                self.calls.append(("retrieve_url", url))
                return RetrievalResult(start_url=url, pages=(home,))

            async def retrieve(self, **kwargs):
                self.calls.append(("retrieve", kwargs.get("website")))
                return RetrievalResult(
                    start_url="https://acme.example/",
                    pages=(contact_page,),
                )

        class Search:
            async def search_companies(self, query, limit=8, **kwargs):
                return []

        retriever = Retriever()
        service = CompanyContactService(
            retriever=retriever, search_provider=Search(),
            ai_provider=object(),
        )
        response = await service.find_contacts(
            CompanyContactSearchRequest(
                name="Acme", website="https://acme.example",
                domain="acme.example",
                evidence_urls=["https://acme.example/"],
            )
        )
        self.assertEqual(response.outcome, "COMPLETED")
        self.assertIn(
            "ventas@acme.example",
            [c.email for c in response.contacts],
        )
        self.assertTrue(response.diagnostics["contact_page_discovery"])

    async def testTransientRetrievalFailureIsRetryableNotNoContacts(self):
        from app.company_contact_service import CompanyContactService
        from app.official_website import RetrievalFailure, RetrievalResult
        from app.schemas import CompanyContactSearchRequest

        class Retriever:
            async def retrieve_url(self, url, **kwargs):
                return RetrievalResult(
                    start_url=url,
                    failures=(RetrievalFailure(
                        url=url, code="total_timeout"
                    ),),
                )

            async def retrieve(self, **kwargs):
                return RetrievalResult(
                    start_url="https://acme.example/",
                    failures=(RetrievalFailure(
                        url="https://acme.example/",
                        code="connection_failed",
                    ),),
                )

        class Search:
            async def search_companies(self, query, limit=8, **kwargs):
                return []

        service = CompanyContactService(
            retriever=Retriever(), search_provider=Search(),
            ai_provider=object(),
        )
        response = await service.find_contacts(
            CompanyContactSearchRequest(
                name="Acme", website="https://acme.example",
                domain="acme.example",
                evidence_urls=["https://acme.example/contacto"],
            )
        )
        self.assertEqual(response.outcome, "INSUFFICIENT_EVIDENCE")
        self.assertTrue(response.diagnostics["retryable"])
        self.assertTrue(response.diagnostics["transient_failure"])

    async def testGenuineNoContactsIsNotRetryable(self):
        from app.company_contact_service import CompanyContactService
        from app.official_website import RetrievalResult
        from app.schemas import CompanyContactSearchRequest

        page = make_page(
            "<html><body><p>Acme, sin canales publicados.</p>"
            "</body></html>",
            "https://acme.example/contacto",
        )

        class Retriever:
            async def retrieve_url(self, url, **kwargs):
                return RetrievalResult(start_url=url, pages=(page,))

            async def retrieve(self, **kwargs):
                return RetrievalResult(
                    start_url="https://acme.example/", pages=(page,)
                )

        class Search:
            async def search_companies(self, query, limit=8, **kwargs):
                return []

        service = CompanyContactService(
            retriever=Retriever(), search_provider=Search(),
            ai_provider=object(),
        )
        response = await service.find_contacts(
            CompanyContactSearchRequest(
                name="Acme", website="https://acme.example",
                domain="acme.example",
                evidence_urls=["https://acme.example/contacto"],
            )
        )
        self.assertEqual(response.outcome, "NO_CONTACTS_FOUND")
        self.assertFalse(response.diagnostics["retryable"])

    def testExternalCandidateBelongingAndExactTokens(self):
        from app.company_contact_service import CompanyContactService
        from app.schemas import (
            CompanyContactCandidate,
            CompanyContactSearchRequest,
        )
        from app.search.base import SearchResult

        service = CompanyContactService(retriever=object())
        request = CompanyContactSearchRequest(
            name="Acme", domain="acme.example"
        )
        diagnostics = {"rejected_external_fields": 0}

        def candidate(**overrides):
            data = dict(
                first_name="Ana", last_name="Pérez",
                job_title="Gerente de Operaciones",
                email="ana.perez@acme.example",
                phone="+18095550100",
                linkedin_url="https://www.linkedin.com/in/ana-perez",
                source_index=0, relevance_score=88,
            )
            data.update(overrides)
            return CompanyContactCandidate(**data)

        # Same name, unrelated company: rejected outright.
        unrelated = [SearchResult(
            title="Ana Pérez - Gerente de Operaciones",
            url="https://otra.example/equipo",
            snippet="Ana Pérez, Gerente de Operaciones en Otra SA. "
                    "ana.perez@acme.example +1 809 555 0100",
        )]
        # Email domain matches, so belonging is evidenced;
        # remove it and the candidate must be rejected.
        self.assertIsNone(service._validate_candidate(
            candidate(email=None), unrelated, "acme.example",
            diagnostics, request,
        ))
        # First name only in evidence: insufficient.
        partial = [SearchResult(
            title="Ana - Acme",
            url="https://directorio.example/acme",
            snippet="Ana trabaja en Acme.",
        )]
        self.assertIsNone(service._validate_candidate(
            candidate(email=None, phone=None, linkedin_url=None),
            partial, "acme.example", diagnostics, request,
        ))
        # Email as substring of a longer address: not a token.
        substring = [SearchResult(
            title="Ana Pérez - Acme",
            url="https://directorio.example/acme",
            snippet="Ana Pérez, Gerente de Operaciones en Acme. "
                    "xana.perez@acme.example",
        )]
        contact = service._validate_candidate(
            candidate(phone=None, linkedin_url=None),
            substring, "acme.example", diagnostics, request,
        )
        self.assertIsNotNone(contact)
        self.assertIsNone(contact.email)
        # Unsupported title and LinkedIn are dropped.
        weak = [SearchResult(
            title="Ana Pérez - Acme",
            url="https://directorio.example/acme",
            snippet="Ana Pérez trabaja en Acme.",
        )]
        contact = service._validate_candidate(
            candidate(email=None, phone=None),
            weak, "acme.example", diagnostics, request,
        )
        self.assertIsNotNone(contact)
        self.assertIsNone(contact.job_title)
        self.assertIsNone(contact.linkedin_url)
        self.assertEqual(
            contact.verification_status, UNVERIFIED_SUGGESTION
        )


if __name__ == "__main__":
    unittest.main()
