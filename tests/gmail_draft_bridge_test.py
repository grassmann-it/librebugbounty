#!/usr/bin/env python3
"""Offline Gmail bridge tests: fake auth, fake Gmail, temporary private state."""
import base64
from email.message import EmailMessage
from email.parser import BytesParser
from email.policy import SMTP
import hashlib
import importlib.util
from io import BytesIO, StringIO
import json
import os
from pathlib import Path
import signal
import socket
import struct
import tempfile
import threading
import time
import unittest
from unittest.mock import ANY as ANY_CREATED
from unittest.mock import MagicMock, patch
import uuid
from urllib.error import HTTPError
from urllib.request import HTTPRedirectHandler


SPEC = importlib.util.spec_from_file_location("gmail_draft_bridge", Path(__file__).parents[1] / "bin/gmail-draft-bridge.py")
bridge = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(bridge)


def encode(recipient, subject, body):
    mail = EmailMessage(policy=SMTP)
    mail["To"] = recipient
    mail["Subject"] = subject
    mail["MIME-Version"] = "1.0"
    mail["Content-Type"] = 'text/plain; charset="utf-8"'
    mail["Content-Transfer-Encoding"] = "base64"
    mail.set_payload(base64.encodebytes(body.encode()).decode("ascii"))
    return mail.as_bytes()


def http_error(status, detail, retry_after=None):
    headers = {"Retry-After": retry_after, "Authorization": "PRIVATE_HEADER"}
    payload = json.dumps({"error": detail, "error_description": "PRIVATE_BODY"}).encode()
    return HTTPError("https://example.invalid/PRIVATE_URL", status, "PRIVATE_MESSAGE", headers, BytesIO(payload))


class FakeClient:
    def __init__(self):
        self.auth_calls = self.create_calls = self.read_calls = 0
        self.forced_refreshes = 0
        self.auth_error = self.create_error = self.read_error = None
        self.transform = lambda value: value
        self.raw = None
        self.before_create = None
        self.sent_value = None
        self.tracking = FakeTrackingReader()

    def authenticate(self, account, *, force_refresh=False):
        self.auth_calls += 1
        self.forced_refreshes += force_refresh
        if self.auth_error:
            raise self.auth_error

    def encode(self, recipient, subject, body):
        return encode(recipient, subject, body)

    def create(self, raw):
        self.create_calls += 1
        self.raw = raw
        if self.before_create:
            self.before_create()
        if self.create_error:
            raise self.create_error
        return {"draft_id": "draft_fixture_123"}

    def read(self, draft_id):
        self.read_calls += 1
        if self.read_error:
            raise self.read_error
        stored = {"id": draft_id, "message": {"id": "message_fixture_456", "labelIds": ["DRAFT"],
                    "raw": base64.urlsafe_b64encode(self.raw).decode("ascii")}}
        return self.transform(stored)

    def read_message(self, message_id):
        return self.sent_value


class FakeTrackingReader:
    def __init__(self):
        self.draft_value = None
        self.messages = {}
        self.thread_value = None
        self.matches = set()
        self.recipient_subject_matches = set()
        self.calls = []
        self.sent_page = {}

    def sent_search_page(self, query, limit, token=None):
        self.calls.append(("sent_search", query, limit, token))
        return self.sent_page

    def draft(self, ident, *, raw=False):
        self.calls.append(("draft_raw" if raw else "draft", ident))
        return self.draft_value

    def message(self, ident):
        self.calls.append(("message", ident))
        return self.messages.get(ident)

    def sent_headers(self, ident):
        self.calls.append(("sent_headers", ident))
        return self.messages.get(ident)

    def matching_ids(self, marker, before_page=None):
        if before_page is not None:
            before_page()
        self.calls.append(("search", marker))
        return self.matches

    def recipient_subject_ids(self, recipient, subject, created_at):
        self.calls.append(("recipient_subject_search", recipient, subject, created_at))
        return self.recipient_subject_matches

    def recipient_sent_ids(self, recipient, created_at):
        self.calls.append(("recipient_sent_search", recipient, created_at))
        return set(getattr(self, "recipient_sent_matches", set()))

    def subject_sent_ids(self, subject, created_at):
        self.calls.append(("subject_sent_search", subject, created_at))
        return set(getattr(self, "subject_sent_matches", set()))

    def thread(self, ident):
        self.calls.append(("thread", ident))
        return self.thread_value


class ReplacementClient(FakeClient):
    def __init__(self):
        super().__init__()
        self.draft_id = None
        self.message_id = None
        self.update_error = None
        self.lose_update_response = False
        self.lose_delete_response = False
        self.sent_in_thread = False
        self.before_revision_read = None
        self.next_read = None
        self.mutations = []
        self.tracking.thread = self.thread

    def create(self, raw):
        super().create(raw)
        self.draft_id = f"draft-{self.create_calls}"
        self.message_id = f"created-{self.create_calls}"
        self.mutations.append(("create", self.draft_id))
        return {"draft_id": self.draft_id}

    def read(self, draft_id):
        if self.next_read:
            callback, self.next_read = self.next_read, None
            callback()
        if draft_id != self.draft_id:
            return None
        self.read_calls += 1
        return self.transform({"id": draft_id, "message": {"id": self.message_id, "threadId": "thread-fixture",
            "labelIds": ["DRAFT"], "raw": base64.urlsafe_b64encode(self.raw).decode("ascii")}})

    def thread(self, ident):
        self.tracking.calls.append(("thread", ident))
        self.next_read = self.before_revision_read
        members = [{"id": self.message_id, "labelIds": ["DRAFT"]}]
        if self.sent_in_thread:
            members.append({"id": "sent-message", "labelIds": ["SENT"]})
        return {"id": ident, "messages": members}

    def update(self, draft_id, raw):
        self.mutations.append(("update", draft_id))
        if self.update_error:
            raise self.update_error
        self.raw = raw
        self.message_id = "updated-message"
        if self.lose_update_response:
            raise bridge.BridgeError("uncertain")
        return self.message_id

    def delete(self, draft_id):
        self.mutations.append(("delete", draft_id))
        self.draft_id = None
        if self.lose_delete_response:
            raise bridge.BridgeError("uncertain")


class TextEditClient(FakeClient):
    def __init__(self):
        super().__init__()
        self.drafts = {}
        self.events = []
        self.sent_in_thread = False
        self.tracking.thread = self.thread

    def encode(self, recipient, subject, body):
        return b"X-Fixture: Keep this folded\r\n\t header verbatim\r\n" + encode(recipient, subject, body)

    def create(self, raw):
        self.create_calls += 1
        draft_id, message_id = f"draft-{self.create_calls}", f"message-{self.create_calls}"
        self.events.append(("create", draft_id))
        self.drafts[draft_id] = {"id": draft_id, "message": {"id": message_id, "threadId": draft_id,
            "labelIds": ["DRAFT"], "raw": base64.urlsafe_b64encode(raw).decode("ascii")}}
        return {"draft_id": draft_id, "message_id": message_id}

    def delete(self, draft_id):
        self.events.append(("delete", draft_id))
        del self.drafts[draft_id]

    def read(self, draft_id):
        self.events.append(("read", draft_id))
        return self.transform(self.drafts[draft_id]) if draft_id in self.drafts else None

    def find_drafts(self, rfc822_message_id):
        self.events.append(("find_drafts", rfc822_message_id))
        found = {}
        for draft_id, draft in self.drafts.items():
            _, _, _, mail = bridge.text_edit_mime(draft)
            if mail.get_all("Message-ID", []) == ["<" + rfc822_message_id + ">"]:
                found[draft_id] = draft["message"]["id"]
        return found

    def thread(self, draft_id):
        members = [self.drafts[draft_id]["message"]]
        if self.sent_in_thread:
            members.append({"id": "sent-message", "labelIds": ["SENT"]})
        return {"id": draft_id, "messages": members}


class BridgeTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        (self.root / ".local").mkdir()
        self.client = FakeClient()
        self.mx = MagicMock(return_value=["mx.example.invalid."])
        self.writer = bridge.Coordinator(self.root, "writer@example.invalid", self.root / "receipts",
            client_factory=lambda: self.client, helper_receipt_dir=self.root / "helper", mx_resolver=self.mx)
        self.request = {
            "version": 1, "operation": "create", "account": "writer@example.invalid",
            "attempt_id": str(uuid.uuid4()), "case_key": "a" * 64, "fingerprint": "b" * 64,
            "recipient": "security@example.invalid", "subject": "Sicherheitsmeldung – Rückfrage",
            "body": "Guten Tag,\n\nDie bestätigte Fundstelle: <PoC>\n\nMit freundlichen Grüßen",
        }
        self.rehash()

    def test_sent_search_returns_exact_to_cc_bcc_matches_and_a_page_token(self):
        reader = self.client.tracking
        reader.sent_page = {"messages": [{"id": key} for key in ("cc-match", "bcc-match", "wrong", "draft", "old")],
                            "nextPageToken": "page-2"}
        for ident, header, address, labels, date in (
                ("cc-match", "Cc", "Security <SECURITY@example.invalid>", ["SENT"], 2000),
                ("bcc-match", "Bcc", "ops@example.invalid", ["SENT"], 2500),
                ("wrong", "To", "ops@other-example.invalid", ["SENT"], 2000),
                ("draft", "To", "ops@example.invalid", ["DRAFT"], 2000),
                ("old", "To", "ops@example.invalid", ["SENT"], 999)):
            reader.messages[ident] = {"id": ident, "threadId": "thread-1", "labelIds": labels, "internalDate": str(date),
                                      "payload": {"headers": [{"name": header, "value": address},
                                                              {"name": "Subject", "value": "Security report: example.invalid"}]}}
        request = {"version": 1, "operation": "sent_search", "account": self.request["account"]}
        results = self.writer.handle(request | {"recipient_domain": "Example.Invalid", "since": 1, "limit": 5})
        self.assertEqual("searched", results["state"])
        self.assertEqual("page-2", results["next_page_token"])
        self.assertEqual({
            "message_id": "cc-match", "thread_id": "thread-1", "sent_at": 2000,
            "to": [], "cc": ["security@example.invalid"], "bcc": [], "subject": "Security report: example.invalid",
        }, results["messages"][0])
        self.assertEqual(["cc-match", "bcc-match"], [row["message_id"] for row in results["messages"]])
        self.assertEqual(("sent_search", "in:sent {to:@example.invalid cc:@example.invalid bcc:@example.invalid} after:1",
                          5, None), reader.calls[0])
        results = self.writer.handle(request | {"recipient": "ops@example.invalid", "since": 1, "page_token": "second"})
        self.assertEqual(["bcc-match"], [row["message_id"] for row in results["messages"]])
        self.assertEqual(("sent_search", "in:sent {to:ops@example.invalid cc:ops@example.invalid bcc:ops@example.invalid} after:1",
                          bridge.SENT_SEARCH_LIMIT, "second"), reader.calls[6])
        self.assertEqual(2, self.client.auth_calls)
        self.assertEqual(0, self.client.forced_refreshes)
        self.assertEqual(0, self.client.create_calls)
        self.assertEqual([self.writer.ledger.path], list(self.writer.receipt_dir.iterdir()))
        with self.writer.ledger.connect() as db:
            self.assertEqual(0, db.execute("SELECT count(*) FROM gmail_attempt").fetchone()[0])

    def test_sent_search_rejects_invalid_input_before_authentication(self):
        request = {"version": 1, "operation": "sent_search", "account": self.request["account"]}
        for options in ({}, {"recipient": "x@example.invalid", "recipient_domain": "example.invalid"},
                        {"recipient_domain": "example.invalid in:drafts"}, {"recipient_domain": "-bad.invalid"},
                        {"recipient": "wrong address"}, {"recipient": "x@wrong-.invalid"},
                        {"recipient_domain": "example.invalid", "since": True},
                        {"recipient_domain": "example.invalid", "limit": bridge.SENT_SEARCH_LIMIT + 1}):
            self.assertEqual("invalid_request", self.writer.handle(request | options)["error_code"])
        self.assertEqual(0, self.client.auth_calls)

    def test_sent_search_refreshes_once_after_a_401_in_profile_or_page_reads(self):
        request = {"version": 1, "operation": "sent_search", "account": self.request["account"],
                   "recipient_domain": "example.invalid", "page_token": "second"}
        for failure_site in ("profile", "list", "message", "persistent"):
            with self.subTest(failure_site=failure_site), patch("sys.stderr", new_callable=StringIO):
                first, refreshed = FakeClient(), FakeClient()
                clients = MagicMock(side_effect=[first, refreshed])
                self.writer.client_factory = clients
                error = http_error(401, {"status": "UNAUTHENTICATED"})
                if failure_site == "profile":
                    first.auth_error = error
                elif failure_site == "message":
                    first.tracking.sent_page = {"messages": [{"id": "message-1"}]}
                    first.tracking.message = MagicMock(side_effect=bridge.GmailHttpError(error))
                else:
                    first.tracking.sent_search_page = MagicMock(side_effect=bridge.GmailHttpError(error))
                if failure_site == "persistent":
                    refreshed.auth_error = http_error(401, {"status": "UNAUTHENTICATED"})
                reply = self.writer.handle(request)
                self.assertEqual(2, clients.call_count)
                self.assertEqual((1, 0), (first.auth_calls, first.forced_refreshes))
                self.assertEqual((1, 1), (refreshed.auth_calls, refreshed.forced_refreshes))
                if failure_site == "persistent":
                    self.assertEqual("gmail_auth_failed", reply["error_code"])
                else:
                    self.assertEqual("searched", reply["state"])
                    self.assertEqual("second", refreshed.tracking.calls[0][3])

    def test_sent_search_rate_limit_reports_backoff_without_reauthentication(self):
        request = {"version": 1, "operation": "sent_search", "account": self.request["account"],
                   "recipient_domain": "example.invalid"}
        for status, detail, retry_after, expected in (
                (429, {}, "45", 45),
                (403, {"errors": [{"reason": "authError"}, {"reason": "rateLimitExceeded"}]}, None, 30)):
            with self.subTest(status=status), patch("sys.stderr", new_callable=StringIO), \
                    patch.object(bridge.time, "monotonic", return_value=1000) as clock:
                self.writer.blocked_until = self.writer.backoff_seconds = 0
                client = FakeClient()
                self.writer.client_factory = lambda: client
                client.tracking.sent_search_page = MagicMock(
                    side_effect=[bridge.GmailHttpError(http_error(status, detail, retry_after)), {}])
                reply = self.writer.handle(request)
                self.assertEqual("gmail_rate_limited", reply["error_code"])
                self.assertEqual(expected, reply["retry_after"])
                self.assertTrue(reply["safe_to_retry"])
                self.assertEqual((1, 0), (client.auth_calls, client.forced_refreshes))

                clock.return_value += 1
                reply = self.writer.handle(request | {"recipient_domain": "other.invalid"})
                self.assertEqual("gmail_rate_limited", reply["error_code"])
                self.assertEqual(expected - 1, reply["retry_after"])
                self.assertEqual(1, client.auth_calls)

                clock.return_value += expected
                self.assertEqual("searched", self.writer.handle(request)["state"])
                self.assertEqual(2, client.auth_calls)

    def confirmed_delete_fixture(self, *, ledger=True):
        client = ReplacementClient()
        client.tracking.draft = lambda draft_id, *, raw=False: client.read(draft_id)
        self.client = client
        if ledger:
            result = self.writer.handle(self.request)
            self.assertTrue(result["ok"])
        else:
            client.create(encode(self.request["recipient"], "Security report: fixture", "Pilot draft."))
        client.mutations.clear()
        return {"version": 1, "operation": "delete_confirmed", "account": self.request["account"],
                "draft_id": client.draft_id, "expected_recipient": self.request["recipient"], "confirm": True,
                "expected_message_id": client.message_id}

    def test_delete_confirmed_backs_up_current_bytes_and_preserves_the_old_ledger_binding(self):
        request = self.confirmed_delete_fixture()
        original = self.status()
        self.client.raw = encode(self.request["recipient"], "Edited subject", "Current user-edited text.")
        self.client.message_id = "edited-message"
        raw = self.client.raw
        self.assertEqual("gmail_changed_by_user", self.writer.handle(request)["error_code"])
        preview = self.writer.handle({key: value for key, value in request.items() if key not in ("confirm", "expected_message_id")}
                                     | {"operation": "preview_confirmed_delete"})
        self.assertEqual("preview", preview["state"])
        self.assertEqual("Edited subject", preview["subject"])
        self.assertEqual("edited-message", preview["message_id"])
        self.assertEqual([], self.client.mutations)
        backups = self.writer.receipt_dir / "confirmed-deletions"
        self.assertFalse(backups.exists())

        real_delete = self.client.delete
        def delete_after_backup(draft_id):
            backup, = backups.glob("*.eml")
            self.assertEqual(raw, backup.read_bytes())
            self.assertEqual(0o600, backup.stat().st_mode & 0o777)
            intent = self.writer.ledger.confirmed_deletion(self.request["account"], draft_id)
            self.assertEqual(("dispatched", "edited-message", backup.name),
                             (intent["phase"], intent["message_id"], intent["backup_id"]))
            real_delete(draft_id)
        self.client.delete = delete_after_backup
        request["expected_message_id"] = preview["message_id"]
        result = self.writer.handle(request)
        self.assertEqual("deleted_internal", result["state"])
        self.assertTrue((backups / result["backup_id"]).exists())
        self.assertEqual("edited-message", result["message_id"])
        final = self.status()
        self.assertEqual("deleted_internal", final["state"])
        self.assertEqual(original["message_id"], final["message_id"])
        self.assertEqual(original["content_sha256"], final["content_sha256"])
        self.assertTrue(self.writer.handle(request)["reused"])
        self.assertEqual("gmail_changed_by_user", self.writer.handle(request | {"expected_message_id": "older"})["error_code"])
        self.assertEqual([("delete", request["draft_id"])], self.client.mutations)

    def test_delete_confirmed_requires_an_unsent_ledger_draft_id(self):
        request = self.confirmed_delete_fixture(ledger=False)
        self.assertEqual("invalid_request", self.writer.handle(request | {"confirm": 1})["error_code"])
        missing_message = {key: value for key, value in request.items() if key != "expected_message_id"}
        self.assertEqual("invalid_request", self.writer.handle(missing_message)["error_code"])
        self.assertEqual(0, self.client.auth_calls)
        subject = "Security report: fixture"
        row = self.writer.ledger.reserve(self.request | {"subject": subject}, "rejected")
        preview = missing_message | {"operation": "preview_confirmed_delete"}
        preview.pop("confirm")
        for operation in (preview, request):
            self.assertEqual("not_lbb_draft", self.writer.handle(operation)["error_code"])
        row = self.writer.ledger.update(row, "rejected", draft_id=request["draft_id"])
        with self.writer.ledger.connect() as db:
            db.execute("UPDATE gmail_attempt SET state='sent' WHERE attempt_id=?", (row["attempt_id"],))
        self.assertEqual("not_lbb_draft", self.writer.handle(request)["error_code"])
        self.assertEqual(0, self.client.auth_calls)
        self.assertEqual([], self.client.mutations)
        self.assertFalse((self.writer.receipt_dir / "confirmed-deletions").exists())
        self.writer.ledger.update(row, "rejected")
        self.assertEqual("deleted_internal", self.writer.handle(request)["state"])
        self.assertEqual([("delete", request["draft_id"])], self.client.mutations)

    def test_delete_confirmed_rejects_sent_trash_and_mismatched_recipient(self):
        request = self.confirmed_delete_fixture()
        for labels in (["SENT"], ["DRAFT", "SENT"], ["TRASH"], ["DRAFT", "TRASH"]):
            with self.subTest(labels=labels):
                self.client.transform = lambda stored: stored | {"message": stored["message"] | {"labelIds": labels}}
                self.assertEqual("not_a_draft", self.writer.handle(request)["error_code"])
        self.client.transform = lambda stored: stored
        self.assertEqual("recipient_mismatch", self.writer.handle(request | {"expected_recipient": "other@example.invalid"})["error_code"])
        self.assertEqual([], self.client.mutations)
        self.assertFalse((self.writer.receipt_dir / "confirmed-deletions").exists())

    def test_delete_confirmed_rejects_backup_failure_and_a_changed_draft_revision(self):
        request = self.confirmed_delete_fixture()
        with patch.object(self.writer, "_save_confirmed_delete_backup", side_effect=OSError):
            self.assertEqual("storage_failed", self.writer.handle(request)["error_code"])
        def changed_revision(draft_id):
            stored = self.client.read(draft_id)
            stored["message"]["id"] = "changed-concurrently"
            return stored
        self.client.tracking.draft = changed_revision
        self.assertEqual("gmail_changed_by_user", self.writer.handle(request)["error_code"])
        self.assertEqual([], self.client.mutations)
        self.assertIsNone(self.writer.ledger.confirmed_deletion(request["account"], request["draft_id"]))

    def test_delete_confirmed_failed_final_read_keeps_only_an_existing_intent(self):
        request = self.confirmed_delete_fixture()
        account, draft_id = request["account"], request["draft_id"]
        ledger = self.writer.ledger
        for prior in (False, True):
            with self.subTest(prior=prior):
                if prior:
                    ledger.begin_confirmed_deletion(account, draft_id, request["expected_message_id"],
                                                    request["expected_recipient"], "old-backup.eml")
                def fail_final_read(ident):
                    self.assertEqual(prior, ledger.confirmed_deletion(account, ident) is not None)
                    raise bridge.BridgeError("unavailable")
                with patch.object(self.client.tracking, "draft", side_effect=fail_final_read):
                    self.assertEqual("unavailable", self.writer.handle(request)["error_code"])
                self.assertEqual(prior, ledger.confirmed_deletion(account, draft_id) is not None)
        ledger.discard_confirmed_deletion(account, draft_id)
        self.assertEqual([], self.client.mutations)

        self.client.draft_id = None
        message_id = request["expected_message_id"]
        self.client.tracking.messages[message_id] = self.sent_message(message_id, int(time.time() * 1000))
        self.assertEqual("draft_missing", self.writer.handle(request)["error_code"])
        self.assertEqual("sent", self.track()["state"])
        self.assertEqual("verified", self.status()["state"])

    def test_delete_confirmed_retries_after_delete_before_ledger_commit(self):
        request = self.confirmed_delete_fixture()
        with patch.object(self.writer.ledger, "finish_confirmed_deletion", side_effect=SystemExit):
            with self.assertRaises(SystemExit):
                self.writer.handle(request)
        intent = self.writer.ledger.confirmed_deletion(request["account"], request["draft_id"])
        self.assertEqual("dispatched", intent["phase"])
        self.assertTrue((self.writer.receipt_dir / "confirmed-deletions" / intent["backup_id"]).is_file())
        self.assertEqual("verified", self.status()["state"])

        self.writer = bridge.Coordinator(self.root, request["account"], self.writer.receipt_dir,
            client_factory=lambda: self.client, helper_receipt_dir=self.writer.helper_dir)
        self.assertEqual("gmail_changed_by_user", self.writer.handle(request | {"expected_message_id": "wrong"})["error_code"])
        result = self.writer.handle(request)
        self.assertEqual(("deleted_internal", True, intent["backup_id"]),
                         (result["state"], result["reused"], result["backup_id"]))
        self.assertEqual("deleted_internal", self.status()["state"])
        self.assertEqual([("delete", request["draft_id"])], self.client.mutations)

    def confirmed_deletion_read(self, request, *, verify_draft):
        read = {key: self.request[key] for key in bridge.RECONCILE}
        return read | {"operation": "reconcile", "deletion_draft_id": request["draft_id"], "verify_draft": verify_draft}

    def test_delete_confirmed_retries_after_losing_the_delete_response(self):
        request = self.confirmed_delete_fixture()
        self.client.lose_delete_response = True
        self.assertEqual("uncertain", self.writer.handle(request)["state"])
        journal = self.writer.ledger.confirmed_deletion(request["account"], request["draft_id"])
        self.assertEqual("dispatched", journal["phase"])
        self.assertEqual("gmail_changed_by_user", self.writer.handle(request | {"expected_message_id": "wrong"})["error_code"])

        result = self.writer.handle(request)
        self.assertEqual(("deleted_internal", True, journal["backup_id"]),
                         (result["state"], result["reused"], result["backup_id"]))
        self.assertEqual("deleted_internal", self.status()["state"])
        self.assertEqual([("delete", request["draft_id"])], self.client.mutations)
        self.assertTrue(self.writer.handle(self.request | {"attempt_id": str(uuid.uuid4())})["ok"])

    def test_delete_confirmed_restart_before_dispatch_keeps_a_renamed_send_unresolved(self):
        request = self.confirmed_delete_fixture()
        ledger = self.writer.ledger
        row = ledger.get(self.request["account"], self.request["case_key"])
        ledger.update(row, "verified")
        self.client.raw = encode(row["recipient"], row["subject"], row["body"])
        with patch.object(ledger, "dispatch_confirmed_deletion", side_effect=SystemExit):
            with self.assertRaises(SystemExit):
                self.writer.handle(request)
        draft_id = request["draft_id"]
        read = self.confirmed_deletion_read(request, verify_draft=True)
        self.assertEqual("delete_readback_pending", self.writer.handle(read)["error_code"])
        self.assertEqual("delete_readback_pending", self.writer.handle(read | {"confirm_deleted": draft_id})["error_code"])

        self.client.draft_id = None
        sent = self.sent_message("renamed", int(time.time() * 1000))
        sent["payload"]["headers"] = [{"name": "To", "value": self.request["recipient"]},
                                     {"name": "From", "value": self.request["account"]},
                                     {"name": "Subject", "value": "Different subject"}]
        self.client.tracking.messages["renamed"] = sent
        for operation in (request, read):
            with self.subTest(operation=operation["operation"]):
                self.assertEqual("delete_tracking_unresolved", self.writer.handle(operation)["error_code"])
                self.assertEqual("deleting", ledger.confirmed_deletion(request["account"], draft_id)["phase"])
        self.assertIn(("recipient_subject_search", self.request["recipient"], self.request["subject"],
                       row["created_at"]), self.client.tracking.calls)
        self.assertEqual("verified", self.status()["state"])
        self.assertEqual([], self.client.mutations)

    def test_delete_confirmed_reconcile_requires_exact_operator_confirmation_before_dispatch(self):
        request = self.confirmed_delete_fixture()
        ledger = self.writer.ledger
        with patch.object(ledger, "dispatch_confirmed_deletion", side_effect=SystemExit):
            with self.assertRaises(SystemExit):
                self.writer.handle(request)
        self.client.draft_id = None
        draft_id = request["draft_id"]
        read = self.confirmed_deletion_read(request, verify_draft=True)
        confirm = read | {"confirm_deleted": draft_id}
        self.assertEqual("invalid_request", self.writer.handle(confirm | {"confirm_deleted": "other-draft"})["error_code"])
        self.assertEqual("invalid_request", self.writer.handle(confirm | {"verify_draft": False})["error_code"])
        with patch.object(self.client.tracking, "message", side_effect=bridge.BridgeError("unavailable")):
            self.assertEqual("unavailable", self.writer.handle(confirm)["error_code"])
        self.assertEqual("deleting", ledger.confirmed_deletion(request["account"], draft_id)["phase"])
        self.assertEqual("delete_readback_pending", self.writer.handle(read | {"verify_draft": False})["state"])
        row = ledger.get(self.request["account"], self.request["case_key"])
        ledger.update(row, "verification_failed")
        self.assertEqual("delete_tracking_unresolved", self.writer.handle(read)["error_code"])
        self.assertEqual("deleted_internal", self.writer.handle(confirm)["state"])
        self.assertEqual("deleted_internal", self.writer.handle(read)["state"])
        self.assertEqual([], self.client.mutations)

    def test_delete_confirmed_does_not_attribute_absence_after_a_rejected_delete(self):
        request = self.confirmed_delete_fixture()
        error = bridge.GmailHttpError(HTTPError("https://example.invalid", 404, "missing", {}, None), code="draft_missing")
        with patch.object(self.client, "delete", side_effect=error):
            self.assertEqual("draft_missing", self.writer.handle(request)["error_code"])
        self.client.draft_id = None
        self.assertEqual("deleting", self.writer.ledger.confirmed_deletion(request["account"], request["draft_id"])["phase"])
        self.assertEqual("delete_tracking_unresolved", self.writer.handle(request)["error_code"])
        self.assertEqual("verified", self.status()["state"])

    def test_delete_confirmed_records_sent_for_the_confirmed_revision(self):
        request = self.confirmed_delete_fixture()
        self.client.raw = encode(self.request["recipient"], "Edited subject", "Current user-edited text.")
        self.client.message_id = request["expected_message_id"] = "edited-message"
        with patch.object(self.writer.ledger, "dispatch_confirmed_deletion", side_effect=SystemExit):
            with self.assertRaises(SystemExit):
                self.writer.handle(request)
        self.client.draft_id = None
        message_id = request["expected_message_id"]
        self.client.tracking.messages[message_id] = self.sent_message(message_id, int(time.time() * 1000))
        read = self.confirmed_deletion_read(request, verify_draft=True)
        result = self.writer.handle(read | {"confirm_deleted": request["draft_id"]})
        self.assertEqual("draft_sent", result["error_code"])
        self.assertEqual(("sent", message_id, "draft_message_id"),
                         tuple(result["tracking"][key] for key in ("state", "message_id", "sent_match")))
        self.assertEqual("sent", self.writer.ledger.confirmed_deletion(request["account"], request["draft_id"])["phase"])
        with patch.object(self.client, "authenticate", side_effect=AssertionError):
            self.assertEqual(result["tracking"], self.writer.handle(read)["tracking"])
            self.assertEqual(result["tracking"], self.writer.handle(request)["tracking"])
        self.assertEqual("case_locked", self.writer.handle(self.request | {"attempt_id": str(uuid.uuid4())})["error_code"])
        self.assertEqual([], self.client.mutations)

    def test_delete_confirmed_prefers_sent_evidence_after_dispatch(self):
        request = self.confirmed_delete_fixture()
        self.client.lose_delete_response = True
        self.assertEqual("uncertain", self.writer.handle(request)["state"])
        message_id = request["expected_message_id"]
        self.client.tracking.messages[message_id] = self.sent_message(message_id, int(time.time() * 1000))
        result = self.writer.handle(request)
        self.assertEqual("draft_sent", result["error_code"])
        self.assertEqual(message_id, result["tracking"]["message_id"])
        self.assertEqual("sent", self.writer.ledger.confirmed_deletion(request["account"], request["draft_id"])["phase"])
        self.assertEqual("verified", self.status()["state"])

    def test_delete_confirmed_reconcile_keeps_a_draft_that_is_still_present(self):
        request = self.confirmed_delete_fixture()
        with (patch.object(self.client, "delete") as delete,
              patch.object(self.writer.ledger, "finish_confirmed_deletion", side_effect=SystemExit)):
            with self.assertRaises(SystemExit):
                self.writer.handle(request)
            delete.assert_called_once_with(request["draft_id"])
        read = {key: self.request[key] for key in ("version", "account", "case_key", "attempt_id", "content_sha256")}
        read |= {"operation": "reconcile", "deletion_draft_id": request["draft_id"], "verify_draft": True}
        result = self.writer.handle(read)
        self.assertFalse(result["ok"])
        self.assertEqual("delete_readback_pending", result["error_code"])
        self.assertEqual("verified", self.status()["state"])
        self.assertEqual([], self.client.mutations)

    def test_create_requires_explicit_mx_before_any_gmail_call_and_can_be_retried(self):
        self.request["recipient"] = "security@Mail.Example.invalid"
        self.rehash()
        for targets, failure in [([], None), (["."], None), ([".", "mx.example.invalid."], None),
                                 ([], TimeoutError())]:
            with self.subTest(targets=targets, failure=failure):
                self.mx.return_value = targets
                self.mx.side_effect = failure
                result = self.writer.handle(self.request)
                self.assertEqual("recipient_mx_missing", result["error_code"])
                self.assertTrue(result["safe_to_retry"])
                self.assertEqual(failure is not None, result["recipient_dns_retryable"])
                self.mx.assert_called_with("mail.example.invalid")
                self.assertEqual((0, 0, 0), (self.client.auth_calls, self.client.create_calls, self.client.read_calls))
                self.assertEqual("not_found", self.status()["error_code"])
        self.mx.side_effect = None
        self.mx.return_value = ["mx.example.invalid."]
        self.assertTrue(self.writer.handle(self.request)["ok"])
        self.mx.reset_mock()
        self.assertTrue(self.writer.handle(self.request)["reused"])
        self.mx.assert_not_called()

    def test_create_accepts_mx_targets_with_underscore_labels(self):
        self.mx.side_effect = None
        self.mx.return_value = ["_dc-mx.0123abcd.example.invalid."]
        self.assertTrue(self.writer.handle(self.request)["ok"])

    def rehash(self):
        self.request["content_sha256"] = bridge.content_hash(*(self.request[x] for x in ("account", "recipient", "subject", "body")))

    def status(self):
        return self.writer.handle({key: self.request[key] for key in ("version", "account", "case_key")} | {"operation": "status"})

    def reconcile(self):
        return self.writer.handle({key: self.request[key] for key in ("version", "account", "case_key", "attempt_id", "content_sha256")} | {"operation": "reconcile"})

    def missing_request(self, receipt, *, apply=False):
        return {key: self.request[key] for key in ("version", "account", "case_key", "attempt_id", "content_sha256")} | {
            "operation": "reconcile", "confirm_missing": receipt["draft_id"], "expected_message_id": receipt["message_id"],
            "commit_missing": apply, "operator": "fixture-operator",
        }

    def test_missing_confirmation_checks_gmail_again_and_frees_the_case_for_normal_create(self):
        self.client = ReplacementClient()
        receipt = self.writer.handle(self.request)
        reader = self.client.tracking
        preview = self.writer.handle(self.missing_request(receipt))
        self.assertEqual("preview", preview["state"])
        self.assertEqual("verified", self.status()["state"])
        marker = bridge.tracking_marker(self.request)
        row = self.writer.ledger.get(self.request["account"], self.request["case_key"], self.request["attempt_id"])
        reads = [("draft", receipt["draft_id"]), ("message", receipt["message_id"]), ("search", marker),
                 ("recipient_subject_search", row["recipient"], row["subject"], row["created_at"])]
        self.assertEqual(reads, reader.calls)
        apply = self.missing_request(receipt, apply=True)
        self.assertEqual("invalid_request", self.writer.handle(apply)["error_code"])

        def confirm_local(prepared):
            self.assertEqual("preview", prepared["state"])
            self.assertEqual("verified", self.status()["state"])

        result = self.writer.handle(apply, confirm_missing=confirm_local)
        self.assertEqual("missing_external", result["state"])
        self.assertEqual(0, result["readback"]["sent_matches"])
        self.assertEqual(reads * 2, reader.calls)
        row = self.writer.ledger.get(self.request["account"], self.request["case_key"], self.request["attempt_id"])
        audit = json.loads(row["missing_evidence"])
        self.assertEqual(result["readback"] | {"operator": "fixture-operator"}, audit)
        self.assertEqual(receipt["message_id"], row["message_id"])
        self.assertEqual(1, self.client.create_calls)

        # A lost apply reply can be recovered only by doing the Gmail checks again.
        reader.matches = {"new-id-in-sent"}
        self.assertEqual("draft_sent", self.writer.handle(apply, confirm_missing=confirm_local)["error_code"])
        reader.matches.clear()
        self.assertEqual("missing_external", self.writer.handle(apply, confirm_missing=lambda _: None)["state"])
        self.assertEqual("case_locked", self.writer.handle(self.request)["error_code"])
        fresh = self.writer.handle(self.request | {"attempt_id": str(uuid.uuid4())})
        self.assertEqual("verified", fresh["state"])
        self.assertNotEqual(receipt["draft_id"], fresh["draft_id"])
        self.assertEqual(2, self.client.create_calls)
        self.assertEqual(2, self.client.read_calls)

    def test_missing_confirmation_for_legacy_unmarked_draft_uses_strict_recipient_check(self):
        receipt = self.writer.handle(self.request)
        request = self.missing_request(receipt, apply=False)
        reader = self.client.tracking
        reader.draft_value = None
        reader.messages.clear()
        with patch.object(self.writer.ledger, "get", wraps=self.writer.ledger.get) as get:
            original = get.side_effect
            def legacy(*args, **kwargs):
                row = self.writer.ledger.__class__.get(self.writer.ledger, *args, **kwargs)
                return None if row is None else {**dict(row), "state": "verified"}
            get.side_effect = legacy
            reader.recipient_sent_matches = {"some-sent-id"}
            self.assertEqual("ambiguous_sent", self.writer.handle(request, confirm_missing=lambda _: self.fail("Unexpected commit"))["error_code"])
            reader.recipient_sent_matches = set()
            reader.subject_sent_matches = {"edited-recipient-sent"}
            self.assertEqual("ambiguous_sent", self.writer.handle(request, confirm_missing=lambda _: self.fail("Unexpected commit"))["error_code"])
            reader.subject_sent_matches = set()
            with patch.object(reader, "recipient_sent_ids", side_effect=bridge.BridgeError("unavailable")):
                self.assertEqual("sent_check_unavailable", self.writer.handle(request, confirm_missing=lambda _: self.fail("Unexpected commit"))["error_code"])
            result = self.writer.handle(request, confirm_missing=lambda _: self.fail("Unexpected commit"))
            self.assertIsNone(result.get("error_code"), result)
            self.assertIn(("recipient_sent_search", receipt.get("recipient", self.request.get("recipient")), ANY_CREATED), [c[:2] + (ANY_CREATED,) for c in reader.calls if c[0] == "recipient_sent_search"])

    def test_missing_confirmation_refuses_present_sent_uncheckable_and_foreign_drafts(self):
        receipt = self.writer.handle(self.request)
        request = self.missing_request(receipt, apply=True)
        reader = self.client.tracking
        reader.draft_value = {"id": receipt["draft_id"]}
        reject = lambda req: self.writer.handle(req, confirm_missing=lambda _: self.fail("Unexpected commit"))
        self.assertEqual("draft_present", reject(request)["error_code"])
        reader.draft_value = None
        reader.messages[receipt["message_id"]] = {"id": receipt["message_id"], "labelIds": ["TRASH"]}
        self.assertEqual("gmail_message_present", reject(request)["error_code"])
        reader.messages.clear()
        reader.matches = {"different-gmail-id"}
        self.assertEqual("draft_sent", reject(request)["error_code"])
        reader.matches.clear()
        with patch.object(reader, "matching_ids", side_effect=bridge.BridgeError("unavailable")):
            self.assertEqual("sent_check_unavailable", reject(request)["error_code"])
        with patch.object(reader, "recipient_subject_ids", side_effect=bridge.BridgeError("unavailable")):
            self.assertEqual("sent_check_unavailable", reject(request)["error_code"])
        self.assertEqual("not_lbb_draft", reject(request | {"confirm_missing": "foreign-draft"})["error_code"])
        self.assertEqual("verified", self.status()["state"])
        self.assertEqual(1, self.client.create_calls)

    def test_missing_confirmation_refuses_if_tracking_observes_a_new_message_id_during_readback(self):
        receipt = self.writer.handle(self.request)
        row = self.writer.ledger.get(self.request["account"], self.request["case_key"], self.request["attempt_id"])

        def sent_search(_marker):
            self.writer.ledger.observe_verified_draft(row, "new-message-id", row["draft_from"])
            return set()

        with patch.object(self.client.tracking, "matching_ids", side_effect=sent_search):
            reply = self.writer.handle(self.missing_request(receipt, apply=True),
                                       confirm_missing=lambda _: self.fail("Unexpected commit"))
        self.assertEqual("gmail_changed_by_user", reply["error_code"])
        self.assertEqual("verified", self.status()["state"])
        self.assertEqual("new-message-id", self.status()["message_id"])

    def track(self, **values):
        request = {key: self.request[key] for key in ("version", "account", "case_key", "attempt_id", "content_sha256")}
        return self.writer.handle(request | {"operation": "track"} | values)

    def sync(self, **values):
        return self.writer.handle({"version": 1, "operation": "sync", "account": self.request["account"],
                                   "offset": 0, "scan_sent": False} | values)

    def test_sync_exports_only_lbb_and_legacy_receipt_metadata_without_auth(self):
        self.writer.handle(self.request)
        case = self.root / "cases" / "old_case"
        case.mkdir(parents=True)
        (case / "source.librebugbounty.json").write_text(json.dumps({
            "domain": "historic.example.invalid", "finding_id": "aabbcc",
            "poc": "PRIVATE SOURCE",
        }))
        (case / "gmail-sent.v001.fixture.json").write_text(json.dumps({
            "state": "applied", "account": self.request["account"],
            "message_id": "sent_legacy", "version": 1, "to": "owner@recipient.invalid",
            "match": "recipient_after_draft", "sent_at": "2026-10-20T01:02:03Z",
            "subject": "PRIVATE SUBJECT", "body": "PRIVATE BODY",
        }))
        (case / "gmail-sent.v002.foreign.json").write_text(json.dumps({
            "state": "applied", "account": "other@example.invalid", "message_id": "private_foreign",
        }))
        result = self.sync()
        self.assertEqual("synced", result["state"])
        self.assertEqual(bridge.BRIDGE_VERSION, result["bridge_version"])
        self.assertEqual(2, result["checked"])
        lbb, old = result["receipts"]
        self.assertEqual(self.request["case_key"], lbb["case_key"])
        self.assertEqual(bridge.tracking_marker(self.request), lbb["marker"])
        self.assertEqual(("sent", "historic.example.invalid", "recipient.invalid", "old_case", 1),
                         tuple(old[k] for k in ("status", "hostname", "recipient_domain", "legacy_case", "legacy_version")))
        self.assertNotRegex(json.dumps(result), r"PRIVATE|owner@|private_foreign|content_sha256|fingerprint")
        self.assertEqual(1, self.client.auth_calls)
        self.assertEqual(result, self.sync())
        self.assertEqual("invalid_request", self.sync(message_ids=["unrelated"])["error_code"])
        self.assertEqual("invalid_request", self.sync(account="someone@example.invalid")["error_code"])
        self.assertEqual(1, self.client.auth_calls)
        self.assertEqual([], self.client.tracking.calls)

    def test_optional_sent_sync_uses_only_known_ids_and_verifies_exact_returned_marker(self):
        self.writer.handle(self.request)
        fixture = self.root / "receipts" / "gmail.v001.legacy.json"
        fixture.write_text(json.dumps({
            "state": "created", "message_id": "legacy_known", "to": "owner@recipient.invalid",
            "hostname": "case.example.invalid", "rfc822_message_id": "report-gen-42@drafts.invalid",
        }))
        now = int(time.time() * 1000)
        wrong = self.sent_message("wrong_marker", now)
        exact = self.sent_message("new_sent_id", now)
        legacy = self.sent_message("legacy_known", now, "owner@recipient.invalid")
        wrong["payload"]["headers"][0]["value"] = "<private@unrelated.invalid>"
        self.client.tracking.messages = {item["id"]: item for item in (wrong, exact, legacy)}
        self.client.tracking.matches = {"new_sent_id", "wrong_marker"}
        result = self.sync(scan_sent=True)
        self.assertEqual(0, result["errors"])
        self.assertEqual(["new_sent_id", "legacy_known"], [row["message_id"] for row in result["receipts"]])
        self.assertTrue(all(row["status"] == "sent" for row in result["receipts"]))
        self.assertEqual([("search", bridge.tracking_marker(self.request))],
                         [call for call in self.client.tracking.calls if call[0] == "search"])
        self.assertEqual({"sent_headers", "draft", "search"}, {call[0] for call in self.client.tracking.calls})
        self.assertEqual(1, self.client.create_calls)
        self.assertEqual(1, self.client.read_calls)

    def test_sync_caps_message_checks_and_resumes_from_the_unfinished_receipt(self):
        for name in ("a", "b", "c"):
            (self.root / "receipts" / f"gmail.v001.{name}.json").write_text(json.dumps({
                "state": "created", "draft_id": "draft-" + name, "message_id": "message-" + name,
            }))
        first = self.sync(scan_sent=True, limit=3, message_budget=3)
        self.assertEqual((1, 3, 1), (first["checked"], first["messages_checked"], first["next_offset"]))
        self.assertEqual(["message-a"], [row["message_id"] for row in first["receipts"]])
        self.assertEqual([("draft", "draft-a"), ("sent_headers", "message-a"), ("draft", "draft-b")], self.client.tracking.calls)
        self.client.tracking.calls.clear()
        next_page = self.sync(scan_sent=True, limit=2, message_budget=4, offset=first["next_offset"])
        self.assertEqual((2, 4, None), (next_page["checked"], next_page["messages_checked"], next_page["next_offset"]))
        self.assertEqual(["message-b", "message-c"], [row["message_id"] for row in next_page["receipts"]])
        self.assertEqual(4, len(self.client.tracking.calls))
        self.assertEqual("invalid_request", self.sync(message_budget=2001)["error_code"])

    def test_rate_limit_blocks_gateway_operations_and_uses_retry_after(self):
        request = self.replacement_request()
        read = MagicMock(side_effect=[
            http_error(403, {"errors": [{"reason": "userRateLimitExceeded"}]}, "45"),
            http_error(429, {"status": "RESOURCE_EXHAUSTED"}),
            http_error(429, {"errors": [{"reason": "rateLimitExceeded"}]}),
        ])
        reader = bridge.DraftTrackingReader("fixture", HTTPRedirectHandler)
        reader._opener.open = read
        self.client.tracking = reader
        with patch.object(bridge.time, "monotonic", return_value=100) as clock, patch("sys.stderr", new_callable=StringIO) as log:
            first = self.track()
            self.assertEqual(("busy", "gmail_rate_limited", 45), (first["state"], first["error_code"], first["retry_after"]))
            clock.return_value = 110
            self.assertEqual(35, self.writer.handle(request)["retry_after"])
            self.assertEqual(35, self.sync(scan_sent=True)["retry_after"])
            self.assertTrue(self.status()["ok"])
            self.assertTrue(self.sync()["ok"])
            self.assertEqual(1, read.call_count)
            clock.return_value = 145
            self.assertEqual(60, self.track()["retry_after"])
            clock.return_value = 205
            self.assertEqual(120, self.track()["retry_after"])
            self.assertEqual([], self.client.mutations)
            self.assertIn("HTTP 403 reason=userRateLimitExceeded error_code=gmail_rate_limited", log.getvalue())
            self.assertIn("HTTP 429 reason=RESOURCE_EXHAUSTED", log.getvalue())
            self.assertNotIn("PRIVATE", log.getvalue())
            self.assertNotIn("PRIVATE", json.dumps(first))

    def test_rate_limited_delete_readback_replays_without_deleting_twice(self):
        request = self.deletion_request()
        reader = bridge.DraftTrackingReader("fixture", HTTPRedirectHandler)
        reader._opener.open = MagicMock(side_effect=[http_error(429, {}, "30"), http_error(404, {})])
        self.client.tracking.draft = reader.draft
        with patch.object(bridge.time, "monotonic", return_value=100) as clock, patch("sys.stderr", new_callable=StringIO):
            busy = self.writer.handle(request)
            self.assertEqual("gmail_rate_limited", busy["error_code"])
            self.assertFalse(busy["safe_to_retry"])
            self.assertEqual("delete_readback_pending", self.status()["state"])
            self.assertEqual("busy", self.writer.handle(request)["state"])
            clock.return_value = 130
            self.assertEqual("deleted_internal", self.writer.handle(request)["state"])
        self.assertEqual([("delete", "draft-1")], self.client.mutations)

    def test_sync_rate_limit_accounts_for_checks_from_the_interrupted_page(self):
        self.writer.handle(self.request)
        reader = bridge.DraftTrackingReader("fixture", HTTPRedirectHandler)
        reader._opener.open = MagicMock(side_effect=[http_error(404, {}), http_error(429, {}, "30")])
        self.client.tracking = reader
        with patch("sys.stderr", new_callable=StringIO):
            busy = self.sync(scan_sent=True, message_budget=20)
        self.assertEqual("gmail_rate_limited", busy["error_code"])
        self.assertEqual(2, busy["messages_checked"])
        self.assertNotIn("next_offset", busy)
        self.assertNotIn("receipts", busy)

    def test_provider_create_rejections_preserve_the_code_and_retry_safety_in_ledger(self):
        with patch("sys.stderr", new_callable=StringIO):
            self.client.create_error = bridge.GmailHttpError(http_error(403, {"errors": [{"reason": "insufficientPermissions"}]}))
            refused = self.writer.handle(self.request)
        self.assertTrue(refused["safe_to_retry"])
        self.assertEqual("gmail_permission_denied", self.status()["error_code"])

    def test_rate_limited_update_retries_without_replacing_the_local_receipt_early(self):
        request = self.replacement_request()
        with patch.object(bridge.time, "monotonic", return_value=100) as clock, patch("sys.stderr", new_callable=StringIO):
            self.client.update_error = bridge.GmailHttpError(http_error(429, {"status": "RESOURCE_EXHAUSTED"}))
            self.assertEqual("busy", self.writer.handle(request)["state"])
            self.assertEqual(self.request["content_sha256"], self.status()["content_sha256"])
            self.client.update_error = None
            clock.return_value = 130
            self.assertTrue(self.writer.handle(request)["ok"])
        self.assertEqual([("update", "draft-1"), ("update", "draft-1")], self.client.mutations)
        self.assertNotEqual(self.request["content_sha256"], self.status()["content_sha256"])

    def test_sent_sync_does_not_accept_a_different_mailbox_at_the_same_domain(self):
        self.writer.handle(self.request)
        message = self.sent_message("sent_to_another", int(time.time() * 1000), "unrelated@example.invalid")
        self.client.tracking.messages = {message["id"]: message}
        self.client.tracking.matches = {message["id"]}
        result = self.sync(scan_sent=True)
        self.assertEqual("draft", result["receipts"][0]["status"])
        self.assertNotIn("unrelated@", json.dumps(result))

    def test_legacy_receipt_is_deleted_only_with_explicit_trash_evidence(self):
        fixture = self.root / "receipts" / "gmail.v001.legacy.json"
        fixture.write_text(json.dumps({"state": "created", "message_id": "legacy_known"}))
        self.assertEqual("draft", self.sync(scan_sent=True)["receipts"][0]["status"])
        self.client.tracking.messages = {"legacy_known": {"id": "legacy_known", "labelIds": ["TRASH"]}}
        self.assertEqual("deleted", self.sync(scan_sent=True)["receipts"][0]["status"])

    def test_scoped_sent_message_projection_requests_headers_only(self):
        reader = bridge.DraftTrackingReader("synthetic", HTTPRedirectHandler)
        with patch.object(reader, "_get", return_value={}) as get:
            reader.sent_headers("known_id")
        get.assert_called_once_with("messages/known_id", {
            "format": "metadata", "metadataHeaders": ["Message-ID", "To", "Cc", "Bcc"],
            "fields": "id,internalDate,labelIds,payload(headers)",
        })

    def test_draft_reader_detects_oversized_raw_content_without_adopting_it(self):
        reader = bridge.DraftTrackingReader("fixture", HTTPRedirectHandler)
        response = MagicMock(status=200)
        response.read.return_value = b" " * (256 * 1024 + 1)
        reader._opener.open = MagicMock()
        reader._opener.open.return_value.__enter__.return_value = response
        with self.assertRaises(bridge.BridgeError) as result:
            reader.draft("draft-1", raw=True)
        self.assertEqual("gmail_changed_by_user", result.exception.code)
        request = reader._opener.open.call_args.args[0]
        self.assertIn("/drafts/draft-1?format=raw&fields=", request.full_url)
        response.read.assert_called_once_with(256 * 1024 + 1)

    def sent_message(self, ident, timestamp, recipient=None):
        return {"id": ident, "threadId": "known_thread", "internalDate": str(timestamp), "labelIds": ["SENT"],
                "payload": {"headers": [{"name": "Message-ID", "value": "<" + bridge.tracking_marker(self.request) + ">"},
                                        {"name": "From", "value": self.request["account"]},
                                        {"name": "Cc", "value": recipient or self.request["recipient"]}]}}

    def test_track_rejects_foreign_scope_before_authentication(self):
        self.assertEqual("not_found", self.track()["error_code"])
        self.writer.handle(self.request)
        before = self.client.auth_calls
        for values in ({"account": "foreign@example.invalid"}, {"attempt_id": str(uuid.uuid4())},
                       {"case_key": "f" * 64}, {"content_sha256": "f" * 64}, {"draft_id": "foreign"}):
            self.assertFalse(self.track(**values)["ok"])
        self.assertEqual(before, self.client.auth_calls)
        self.assertEqual([], self.client.tracking.calls)

    def test_track_reads_only_known_draft_and_adopts_its_verified_revision(self):
        self.writer.handle(self.request)
        tracker = self.client.tracking
        tracker.draft_value = self.client.read("draft_fixture_123")
        tracker.draft_value["message"]["id"] = "new_revision"
        with bridge.file_lock(self.root / ".local/pipeline-gmail.lock"):
            self.assertEqual("exists", self.track()["state"])
        self.assertEqual([("draft_raw", "draft_fixture_123")], tracker.calls)
        row = self.writer.ledger.get(self.request["account"], self.request["case_key"])
        self.assertEqual(("new_revision", "new_revision"), (row["message_id"], row["verified_message_id"]))
        tracker.draft_value = None
        tracker.messages["new_revision"] = self.sent_message("new_revision", int(time.time() * 1000))
        self.assertEqual("sent", self.track()["state"])
        self.assertIn(("message", "new_revision"), tracker.calls)
        self.assertEqual(1, self.client.create_calls)

    def test_track_distinguishes_trash_missing_and_legacy_unknown(self):
        self.writer.handle(self.request)
        tracker = self.client.tracking
        self.assertEqual("deleted", self.track()["state"])
        tracker.messages["message_fixture_456"] = {"id": "message_fixture_456", "labelIds": ["TRASH"]}
        self.assertEqual("deleted", self.track()["state"])
        tracker.messages.clear()
        row = self.writer.ledger.get(self.request["account"], self.request["case_key"])
        self.writer.ledger.update(row, "verified")
        tracker.calls.clear()
        self.assertEqual("deleted", self.track()["state"])
        self.assertEqual([("draft_raw", "draft_fixture_123"), ("message", "message_fixture_456"),
                          ("recipient_subject_search", row["recipient"], row["subject"], row["created_at"])], tracker.calls)

    def test_stage_readback_preserves_tracking_for_a_verified_draft(self):
        self.writer.handle(self.request)
        message_id = "message_fixture_456"
        self.client.read_error = HTTPError(None, 404, "Missing draft", {}, None)
        self.assertEqual("draft_removed", self.reconcile()["error_code"])
        self.assertEqual("deleted", self.track()["state"])
        self.client.sent_value = {"id": message_id, "labelIds": ["SENT"],
                                  "raw": base64.urlsafe_b64encode(self.client.raw).decode("ascii")}
        self.client.tracking.messages[message_id] = self.sent_message(message_id, int(time.time() * 1000))
        self.assertEqual("draft_sent", self.reconcile()["error_code"])
        self.assertEqual("sent", self.track()["state"])
        self.assertEqual(1, self.client.create_calls)

    def test_recipient_subject_search_requires_one_exact_sent_match_after_draft_creation(self):
        self.writer.handle(self.request)
        tracker = self.client.tracking
        row = self.writer.ledger.get(self.request["account"], self.request["case_key"])
        timestamp = row["created_at"] * 1000

        def candidate(ident, sent_at=timestamp, headers=None, labels=None):
            message = self.sent_message(ident, sent_at)
            message["labelIds"] = ["SENT"] if labels is None else labels
            message["payload"]["headers"] = headers or [{"name": "To", "value": "Security <" + row["recipient"] + ">"},
                                                         {"name": "Subject", "value": row["subject"]}]
            tracker.messages[ident] = message
            tracker.recipient_subject_matches.add(ident)

        self.assertEqual("deleted", self.track()["state"])
        candidate("early", timestamp - 1)
        candidate("wrong_subject", headers=[{"name": "To", "value": row["recipient"]},
                                             {"name": "Subject", "value": "Re: " + row["subject"]}])
        candidate("cc_only", headers=[{"name": "Cc", "value": row["recipient"]},
                                      {"name": "Subject", "value": row["subject"]}])
        candidate("more_recipients", headers=[{"name": "To", "value": row["recipient"] + ", another@example.invalid"},
                                             {"name": "Subject", "value": row["subject"]}])
        candidate("not_sent", labels=["INBOX"])
        self.assertEqual("unresolved", self.track()["state"])
        candidate("exact")
        result = self.track()
        self.assertEqual(("sent", "exact", "known_thread", row["created_at"], "recipient_subject"),
                         tuple(result[k] for k in ("state", "message_id", "thread_id", "sent_at", "sent_match")))
        candidate("another")
        self.assertEqual("unresolved", self.track()["state"])
        self.assertEqual(1, self.client.create_calls)

    def test_recipient_subject_query_and_message_projections_are_scoped_to_sent_metadata(self):
        reader = bridge.DraftTrackingReader("fixture", HTTPRedirectHandler)
        calls = []
        reader._get = lambda path, params: calls.append((path, params.copy())) or {}
        reader.recipient_subject_ids("security@example.invalid", 'Subject "quoted"', 123)
        reader.message("sent_id")
        self.assertEqual(("messages", {"q": 'in:sent to:security@example.invalid subject:"Subject \\"quoted\\"" after:123',
                                       "labelIds": "SENT", "maxResults": 50,
                                       "fields": "messages(id),nextPageToken"}), calls[0])
        self.assertEqual("messages/sent_id", calls[1][0])
        self.assertEqual("metadata", calls[1][1]["format"])
        self.assertIn("Subject", calls[1][1]["metadataHeaders"])
        self.assertEqual("id,threadId,internalDate,labelIds,payload(headers)", calls[1][1]["fields"])

    def test_track_earliest_exact_marker_scoped_to_recipient_and_reply_thread(self):
        self.writer.handle(self.request)
        tracker = self.client.tracking
        now = int(time.time() * 1000)
        tracker.matches = {"sent_first", "sent_later"}
        tracker.messages["sent_first"] = self.sent_message("sent_first", now)
        tracker.messages["sent_later"] = self.sent_message("sent_later", now + 500)
        tracker.thread_value = {"id": "known_thread", "messages": [
            {"id": "sent_first", "threadId": "known_thread", "internalDate": str(now), "labelIds": ["SENT"]},
            {"id": "reply_id", "threadId": "known_thread", "internalDate": str(now + 1000), "labelIds": ["INBOX"],
             "payload": {"headers": [{"name": "From", "value": self.request["recipient"]}]}},
        ]}
        result = self.track()
        self.assertEqual(("sent", "sent_first", "known_thread"), (result["state"], result["message_id"], result["thread_id"]))
        self.assertTrue(result["reply_checked"])
        self.assertEqual("lbb_marker", result["sent_match"])
        self.assertEqual((now + 1000) // 1000, result["answered_at"])
        self.assertNotIn(self.request["recipient"], json.dumps(result))
        tracker.messages["sent_later"] = self.sent_message("sent_later", now + 500, "foreign@example.invalid")
        self.assertFalse(self.track()["ok"], "an incomplete or inconsistent result preserves uncertainty")

    def test_sent_list_paginates_in_exact_scope_and_rejects_partial_results(self):
        reader = bridge.DraftTrackingReader("fixture", HTTPRedirectHandler)
        marker = bridge.tracking_marker(self.request)
        pages = [{"messages": [{"id": "first"}], "nextPageToken": "next"}, {"messages": [{"id": "second"}]}]
        with patch.object(reader, "_get", side_effect=pages) as get:
            self.assertEqual({"first", "second"}, reader.matching_ids(marker))
            self.assertEqual("messages", get.call_args.args[0])
            self.assertEqual("rfc822msgid:" + marker, get.call_args.args[1]["q"])
            self.assertEqual("SENT", get.call_args.args[1]["labelIds"])
            self.assertEqual("next", get.call_args.args[1]["pageToken"])
        with patch.object(reader, "_get", side_effect=[pages[0], pages[0]]):
            with self.assertRaises(bridge.BridgeError):
                reader.matching_ids(marker)

    def test_unavailable_logs_only_the_failing_site_and_exception_class(self):
        reader = bridge.DraftTrackingReader("fixture", HTTPRedirectHandler)
        marker = bridge.tracking_marker(self.request)
        page = {"messages": [{"id": "private_id"}], "nextPageToken": "PRIVATE_TOKEN"}
        with patch.object(reader, "_get", side_effect=[page, page]), patch("sys.stderr", new_callable=StringIO) as log:
            with self.assertRaises(bridge.BridgeError):
                reader.matching_ids(marker)
        self.assertEqual("unavailable site=sent_ids.page_token exc=BridgeError\n", log.getvalue())

        read, _ = self.text_edit_requests()
        row = self.writer.ledger.get(read["account"], read["case_key"])
        secret = "PRIVATE_SUBJECT " + row["recipient"]
        self.client.tracking.recipient_subject_matches = {"private_message_id"}
        self.client.tracking.messages["private_message_id"] = {"id": "private_message_id", "labelIds": ["SENT"],
                                                               "internalDate": secret}
        with patch("sys.stderr", new_callable=StringIO) as log:
            self.assertEqual("unavailable", self.writer.handle(read)["error_code"])
        self.assertEqual("unavailable site=check_text_edit_sent.recipient_subject_match exc=ValueError\n"
                         "unavailable site=handle exc=ValueError\n", log.getvalue())
        for private in (secret, row["recipient"], row["subject"], marker, "private_message_id", "draft-1", "PRIVATE"):
            self.assertNotIn(private, log.getvalue())

    def test_construct_and_status_never_touch_auth_or_gmail(self):
        self.assertEqual("not_found", self.status()["error_code"])
        self.assertEqual((0, 0, 0), (self.client.auth_calls, self.client.create_calls, self.client.read_calls))
        self.assertEqual(0o700, (self.root / "receipts").stat().st_mode & 0o777)
        self.assertEqual(0o600, self.writer.ledger.path.stat().st_mode & 0o777)

    def test_create_persists_pending_before_post_and_id_before_read(self):
        self.client.before_create = lambda: self.assertEqual("pending", self.status()["state"])
        previous_read = self.client.read
        def read(ident):
            self.assertEqual(ident, self.status()["draft_id"])
            self.assertEqual("verification_failed", self.status()["state"])
            return previous_read(ident)
        self.client.read = read
        result = self.writer.handle(self.request)
        self.assertTrue(result["ok"])
        self.assertFalse(result["safe_to_retry"])
        self.assertEqual("verified", result["state"])
        self.assertEqual("message_fixture_456", result["message_id"])
        self.assertNotIn("body", result)
        self.assertNotIn(self.request["recipient"], json.dumps(result))

    def test_exact_retry_reuses_and_different_attempt_or_body_never_creates(self):
        self.writer.handle(self.request)
        self.assertTrue(self.writer.handle(self.request)["reused"])
        self.assertEqual(1, self.client.create_calls)
        self.request["attempt_id"] = str(uuid.uuid4())
        self.assertEqual("case_locked", self.writer.handle(self.request)["error_code"])
        self.request["body"] += "\nEdited"
        self.rehash()
        self.assertEqual("case_locked", self.writer.handle(self.request)["error_code"])
        self.assertEqual(1, self.client.create_calls)

    def test_unknown_create_cannot_retry_even_with_changed_content(self):
        self.client.create_error = TimeoutError("private provider details")
        first = self.writer.handle(self.request)
        self.assertEqual("uncertain", first["state"])
        self.assertFalse(first["safe_to_retry"])
        self.assertNotIn("private", json.dumps(first))
        self.client.create_error = None
        self.assertEqual("uncertain", self.reconcile()["state"])
        self.writer.handle(self.request)
        self.request["attempt_id"] = str(uuid.uuid4())
        self.request["body"] += "\nChanged"
        self.rehash()
        self.assertEqual("case_locked", self.writer.handle(self.request)["error_code"])
        self.assertEqual(1, self.client.create_calls)
        self.assertEqual(0, self.client.read_calls)

    def test_known_id_readback_failure_can_only_reconcile(self):
        self.client.read_error = TimeoutError("private response")
        with patch("sys.stderr", new_callable=StringIO) as log:
            first = self.writer.handle(self.request)
        self.assertEqual("verify_failed check=readback\n", log.getvalue())
        self.assertEqual("verification_failed", first["state"])
        self.assertEqual("draft_fixture_123", first["draft_id"])
        sender = "Writer Name <WRITER@example.invalid>"
        self.client.raw = f"From: {sender}\r\n".encode() + self.client.raw
        self.client.read_error = None
        reconciled = self.reconcile()
        self.assertEqual("verified", reconciled["state"])
        self.assertEqual(first["draft_id"], reconciled["draft_id"])
        self.assertEqual(sender, self.writer.ledger.get(self.request["account"], self.request["case_key"])["draft_from"])
        self.assertEqual(1, self.client.create_calls)
        self.assertEqual(2, self.client.read_calls)

    def test_crash_pending_without_id_reconcile_does_not_call_gmail(self):
        self.writer.ledger.reserve(self.request)
        self.assertEqual("uncertain", self.reconcile()["state"])
        self.assertEqual(0, self.client.auth_calls)

    def test_safe_auth_rejection_is_durable_and_requires_new_attempt(self):
        self.client.auth_error = ValueError("secret refresh error")
        first = self.writer.handle(self.request)
        self.assertEqual("rejected", first["state"])
        self.assertTrue(first["safe_to_retry"])
        self.client.auth_error = None
        self.assertEqual(first["state"], self.writer.handle(self.request)["state"])
        self.assertEqual(1, self.client.auth_calls)
        self.request["attempt_id"] = str(uuid.uuid4())
        self.assertEqual("verified", self.writer.handle(self.request)["state"])
        self.assertEqual(1, self.client.create_calls)

    def test_account_mismatch_prevents_create(self):
        self.client.auth_error = bridge.BridgeError("account_mismatch")
        result = self.writer.handle(self.request)
        self.assertEqual("account_mismatch", result["error_code"])
        self.assertTrue(result["safe_to_retry"])
        self.assertEqual(0, self.client.create_calls)

    def test_global_lock_includes_authentication(self):
        with bridge.file_lock(self.root / ".local/pipeline-gmail.lock"):
            result = self.writer.handle(self.request)
        self.assertEqual("busy", result["error_code"])
        self.assertTrue(result["safe_to_retry"])
        self.assertEqual(0, self.client.auth_calls)
        self.assertEqual("rejected", self.writer.handle(self.request)["state"])

    def test_helper_lock_includes_authentication(self):
        bridge.private_directory(self.root / "helper")
        with bridge.file_lock(self.root / "helper/.gmail.lock"):
            result = self.writer.handle(self.request)
        self.assertEqual("busy", result["error_code"])
        self.assertEqual(0, self.client.auth_calls)

    def test_reconcile_busy_or_auth_failure_never_makes_create_retry_safe(self):
        self.client.read_error = TimeoutError()
        self.writer.handle(self.request)
        with bridge.file_lock(self.root / ".local/pipeline-gmail.lock"):
            self.assertFalse(self.reconcile()["safe_to_retry"])
        self.client.auth_error = ValueError("auth failed")
        result = self.reconcile()
        self.assertFalse(result["safe_to_retry"])
        self.assertEqual("verification_failed", result["state"])
        self.assertEqual(1, self.client.create_calls)

    def test_positive_helper_receipt_blocks_case_even_after_edits(self):
        bridge.private_directory(self.root / "helper")
        raw = encode(self.request["recipient"], self.request["subject"], self.request["body"])
        ident = hashlib.sha256(self.request["account"].encode() + b"\0" + raw).hexdigest()
        (self.root / "helper" / (ident + ".json")).write_text('{"state":"pending"}')
        result = self.writer.handle(self.request)
        self.assertEqual("known_receipt", result["error_code"])
        self.assertFalse(result["safe_to_retry"])
        self.request["attempt_id"] = str(uuid.uuid4())
        self.request["body"] += "\nEdited"
        self.rehash()
        self.assertEqual("case_locked", self.writer.handle(self.request)["error_code"])
        self.assertEqual(0, self.client.create_calls)

    def test_post_create_storage_failure_preserves_known_id_and_blocks_retry(self):
        with patch.object(self.writer.ledger, "update", side_effect=OSError("disk error")):
            result = self.writer.handle(self.request)
        self.assertEqual("verification_failed", result["state"])
        self.assertEqual("draft_fixture_123", result["draft_id"])
        self.assertFalse(result["safe_to_retry"])
        self.assertEqual("pending", self.writer.handle(self.request)["state"])
        self.assertEqual(1, self.client.create_calls)

    def test_wrong_hash_extra_fields_invalid_address_and_controls_fail_before_auth(self):
        for changes in ({"content_sha256": "c" * 64}, {"token_path": "/private"},
                        {"recipient": "one@example.invalid,two@example.invalid"},
                        {"subject": "Hello\r\nBcc: bad@example.invalid"},
                        {"body": "bad\x00body"}, {"account": "other@example.invalid"},
                        {"version": True}, {"operation": "send"}):
            with self.subTest(changes=changes):
                result = self.writer.handle(self.request | changes)
                self.assertEqual("invalid_request", result["error_code"])
        self.assertEqual(0, self.client.auth_calls)

    def test_status_is_receipt_only_even_when_credentials_become_unavailable(self):
        self.writer.handle(self.request)
        self.client.auth_error = ValueError("unavailable")
        result = self.status()
        self.assertEqual("verified", result["state"])
        self.assertEqual(1, self.client.auth_calls)

    def test_reconcile_requires_original_attempt_and_content_digest(self):
        self.writer.handle(self.request)
        self.request["content_sha256"] = "d" * 64
        self.assertEqual("case_locked", self.reconcile()["error_code"])
        self.assertEqual(1, self.client.read_calls)

    def test_verification_rejects_cc_bcc_duplicate_headers_sent_wrong_subject_body(self):
        row = self.writer.ledger.reserve(self.request)
        row["draft_id"] = "draft_fixture_123"
        original = encode(self.request["recipient"], self.request["subject"], self.request["body"])
        mutations = [
            lambda raw: b"Cc: attacker@example.invalid\r\n" + raw,
            lambda raw: b"Bcc: \r\n" + raw,
            lambda raw: b"To: security@example.invalid\r\n" + raw,
            lambda raw: b"Subject: Another\r\n" + raw,
            lambda raw: encode("attacker@example.invalid", self.request["subject"], self.request["body"]),
            lambda raw: encode(self.request["recipient"], "Different", self.request["body"]),
            lambda raw: encode(self.request["recipient"], self.request["subject"], self.request["body"] + "\n"),
        ]
        for mutate in mutations:
            stored = {"id": row["draft_id"], "message": {"id": "message123", "labelIds": ["DRAFT"],
                "raw": base64.urlsafe_b64encode(mutate(original)).decode()}}
            with self.subTest(raw=mutate.__name__):
                with self.assertRaises(bridge.BridgeError):
                    bridge.verify_draft(stored, row)
        for labels in ([], ["SENT"], ["DRAFT", "SENT"]):
            stored = {"id": row["draft_id"], "message": {"id": "message123", "labelIds": labels,
                "raw": base64.urlsafe_b64encode(original).decode()}}
            with self.assertRaises(bridge.BridgeError):
                bridge.verify_draft(stored, row)

    def test_explicit_known_draft_reconcile_reverifies_all_bytes(self):
        self.writer.handle(self.request)
        original = self.client.raw
        self.client.raw = original.replace(b"security@example.invalid", b"changed@example.invalid")
        result = self.reconcile()
        self.assertEqual("verification_failed", result["state"])
        self.assertEqual("gmail_changed_by_user", result["error_code"])
        self.assertFalse(result["ok"])
        self.assertFalse(result["safe_to_retry"])

    def replacement_request(self, create=True):
        self.client = ReplacementClient()
        if create:
            self.assertTrue(self.writer.handle(self.request)["ok"])
        self.client.mutations.clear()
        return {key: self.request[key] for key in ("version", "account", "case_key", "recipient", "body")} | {
            "operation": "replace", "origin": "manual", "draft_id": "draft-1", "subject": "Neuer Betreff",
            "expected_content_sha256": self.request["content_sha256"], "fingerprint": "d" * 64,
        }

    def deletion_request(self):
        self.replacement_request()
        return self.delete_request_for_current_draft()

    def delete_request_for_current_draft(self):
        return {key: self.request[key] for key in ("version", "account", "case_key", "attempt_id", "content_sha256")} | {
            "operation": "delete", "origin": "manual", "draft_id": "draft-1",
        }

    def test_automatic_mutations_are_disabled_before_gmail_access(self):
        replacement = self.replacement_request()
        deletion = self.delete_request_for_current_draft()
        with patch.object(self.writer, "client_factory") as client_factory:
            for request in (replacement, deletion):
                for origin in ("auto", None):
                    with self.subTest(operation=request["operation"], origin=origin):
                        payload = dict(request, origin=origin)
                        if origin is None:
                            del payload["origin"]
                        result = self.writer.handle(payload)
                        self.assertEqual("auto_mutations_disabled", result["error_code"])
                        self.assertFalse(result["safe_to_retry"])
            client_factory.assert_not_called()
        self.assertEqual([], self.client.mutations)
        self.assertTrue(self.writer.handle(replacement)["ok"])
        deletion["content_sha256"] = self.status()["content_sha256"]
        self.assertTrue(self.writer.handle(deletion)["ok"])

    def test_bridge_can_opt_in_to_automatic_mutations(self):
        self.writer = bridge.Coordinator(self.root, self.request["account"], self.root / "receipts",
            client_factory=lambda: self.client, helper_receipt_dir=self.root / "helper", auto_mutations=True, mx_resolver=self.mx)
        request = self.deletion_request()
        self.assertEqual("invalid_request", self.writer.handle(request | {"origin": "worker"})["error_code"])
        self.assertTrue(self.writer.handle(request | {"origin": "auto"})["ok"])

    def test_delete_requires_bound_draft_and_unsent_thread_and_takes_the_writer_lock(self):
        request = self.deletion_request()
        before = self.client.auth_calls
        self.assertEqual("not_verified", self.writer.handle(request | {"draft_id": "unrelated"})["error_code"])
        self.assertEqual("not_verified", self.writer.handle(request | {"content_sha256": "d" * 64})["error_code"])
        with bridge.file_lock(self.root / ".local/pipeline-gmail.lock"):
            self.assertEqual("busy", self.writer.handle(request)["error_code"])
        self.assertEqual(before, self.client.auth_calls)
        self.client.sent_in_thread = True
        self.assertEqual("already_sent", self.writer.handle(request)["error_code"])
        self.client.sent_in_thread = False
        self.client.transform = lambda draft: draft | {"message": draft["message"] | {"labelIds": ["DRAFT", "TRASH"]}}
        self.assertEqual("draft_missing", self.writer.handle(request)["error_code"])
        self.client.draft_id = None
        self.assertEqual("draft_missing", self.writer.handle(request)["error_code"])
        self.assertEqual([], self.client.mutations)

    def test_delete_keeps_user_edits_to_recipient_subject_or_body(self):
        request = self.deletion_request()
        original = self.client.raw
        changed = {
            "recipient": "changed@example.invalid",
            "subject": "Geänderter Betreff",
            "body": "Die bestätigte Fundstelle wurde ergänzt.",
        }
        for field, value in changed.items():
            with self.subTest(field=field):
                content = {key: self.request[key] for key in changed} | {field: value}
                self.client.raw = encode(**content)
                result = self.writer.handle(request)
                self.assertEqual("gmail_changed_by_user", result["error_code"])
                self.assertEqual("verified", self.status()["state"])
                self.assertEqual([], self.client.mutations)
        self.client.raw = original
        self.assertTrue(self.writer.handle(request)["ok"])
        self.assertEqual([("delete", "draft-1")], self.client.mutations)

    def test_delete_requires_readback_and_replays_without_another_mutation_even_after_a_new_draft(self):
        request = self.deletion_request()
        self.client.tracking.draft_value = {"id": "draft-1", "message": {"id": "created-1", "labelIds": ["DRAFT"]}}
        self.assertEqual("delete_readback_pending", self.writer.handle(request)["error_code"])
        self.assertEqual("delete_readback_pending", self.status()["state"])
        self.writer = bridge.Coordinator(self.root, request["account"], self.root / "receipts",
            client_factory=lambda: self.client, helper_receipt_dir=self.root / "helper", mx_resolver=self.mx)
        self.client.tracking.draft_value = None
        deleted = self.writer.handle(request)
        self.assertEqual(("deleted_internal", "draft-1", "created-1"),
                         tuple(deleted[key] for key in ("state", "draft_id", "message_id")))
        self.assertTrue(deleted["ok"])
        self.assertEqual(deleted["deleted_at"], self.status()["deleted_at"])
        self.assertEqual([("delete", "draft-1")], self.client.mutations)
        self.assertEqual([], self.sync()["receipts"])
        self.assertTrue(self.writer.handle(self.request | {"attempt_id": str(uuid.uuid4())})["ok"])
        before = self.client.auth_calls
        self.assertEqual(deleted, self.writer.handle(request))
        self.assertEqual(before, self.client.auth_calls)
        self.assertEqual([("delete", "draft-1"), ("create", "draft-2")], self.client.mutations)

    def test_deletion_reconcile_reads_the_bound_tombstone_without_gmail(self):
        request = self.deletion_request()
        deleted = self.writer.handle(request)
        self.assertTrue(deleted["ok"], deleted)
        self.assertTrue(self.writer.handle(self.request | {"attempt_id": str(uuid.uuid4())})["ok"])
        auth_calls = self.client.auth_calls
        read = {k: request[k] for k in bridge.RECONCILE} | {
            "operation": "reconcile", "deletion_draft_id": request["draft_id"], "verify_draft": False,
        }
        self.assertEqual(deleted["attempt_id"], self.writer.handle(read)["attempt_id"])
        self.assertEqual("deleted_internal", self.writer.handle(read)["state"])
        self.assertEqual("not_found", self.writer.handle(read | {"content_sha256": "e" * 64})["error_code"])
        self.assertEqual(auth_calls, self.client.auth_calls)
        self.assertEqual([("delete", "draft-1"), ("create", "draft-2")], self.client.mutations)

    def test_deletion_reconcile_verifies_a_draft_without_mutating_it(self):
        request = self.deletion_request()
        read = {k: request[k] for k in bridge.RECONCILE} | {
            "operation": "reconcile", "deletion_draft_id": request["draft_id"], "verify_draft": False,
        }
        auth_calls = self.client.auth_calls
        self.assertEqual("verified", self.writer.handle(read)["state"])
        self.assertEqual(auth_calls, self.client.auth_calls)
        live = read | {"verify_draft": True}
        self.assertEqual("verified", self.writer.handle(live)["state"])
        self.client.message_id = "operator-save"
        self.assertEqual("gmail_changed_by_user", self.writer.handle(live)["error_code"])
        self.assertEqual([], self.client.mutations)

    def test_delete_with_a_lost_acknowledgement_cannot_attribute_an_absent_draft_to_the_bridge(self):
        request = self.deletion_request()
        self.client.lose_delete_response = True
        self.assertEqual("uncertain", self.writer.handle(request)["error_code"])
        self.assertEqual("draft_missing", self.writer.handle(request)["error_code"])
        self.assertEqual("verified", self.status()["state"])
        self.assertEqual([("delete", "draft-1")], self.client.mutations)

    def test_replace_updates_verifies_and_journals_the_old_content(self):
        request = self.replacement_request() | {"expected_message_id": "created-1"}
        result = self.writer.handle(request)
        self.assertTrue(result["ok"], result)
        self.assertEqual(("draft-1", "updated-message"), (result["draft_id"], result["message_id"]))
        self.assertEqual([("update", "draft-1")], self.client.mutations)
        self.assertIn(("thread", "thread-fixture"), self.client.tracking.calls)
        row = self.writer.ledger.get(request["account"], request["case_key"])
        self.assertEqual(("Neuer Betreff", request["fingerprint"], result["content_sha256"]),
                         (row["subject"], row["fingerprint"], row["content_sha256"]))
        history = self.writer.ledger.replacement(row)
        old = json.loads(history["old_receipt"])
        self.assertEqual(("draft-1", "created-1", self.request["body"]), (old["draft_id"], old["message_id"], old["body"]))
        self.assertGreater(history["replaced_at"], 0)
        self.assertTrue(self.writer.handle(request)["reused"])
        self.assertEqual([("update", "draft-1")], self.client.mutations)

    def replacement_read_request(self, request):
        return {key: request[key] for key in ("version", "account", "case_key", "recipient", "subject", "body",
                                              "fingerprint", "expected_content_sha256")} | {
            "operation": "reconcile", "attempt_id": self.request["attempt_id"],
            "replacement_draft_id": request["draft_id"],
            "expected_message_id": request.get("expected_message_id", "created-1"),
            "content_sha256": bridge.content_hash(request["account"], request["recipient"], request["subject"], request["body"]),
        }

    def test_stage_replacement_reconcile_refuses_open_journal(self):
        request = self.replacement_request()
        row = self.writer.ledger.get(request["account"], request["case_key"])
        entry = self.writer.ledger.begin_replacement(row, bridge.validate_request(request, request["account"]), row["message_id"])
        read = self.replacement_read_request(request)
        before = self.client.auth_calls
        for phase in ("updating", "updated"):
            with self.subTest(phase=phase):
                self.writer.ledger.replacement_phase(entry, phase, "draft-1", "updated-message")
                result = self.writer.handle(read)
                self.assertEqual("replacement_in_flight", result["error_code"])
                self.assertEqual(phase, self.writer.ledger.replacement(row)["phase"])
        self.assertEqual(before, self.client.auth_calls)
        self.assertEqual([], self.client.mutations)

    def test_stage_replace_rejects_a_same_content_save_already_observed_by_tracking(self):
        request = self.replacement_request() | {"expected_message_id": "created-1"}
        self.client.message_id = "same-content-save"
        self.client.tracking.draft_value = self.client.read("draft-1")
        self.assertEqual("exists", self.track()["state"])
        self.assertEqual("same-content-save", self.status()["message_id"])
        self.assertEqual("gmail_changed_by_user", self.writer.handle(request)["error_code"])
        self.assertEqual([], self.client.mutations)

    def test_stage_replacement_reconcile_requires_the_completed_journal_message_id(self):
        request = self.replacement_request() | {"expected_message_id": "created-1"}
        read = self.replacement_read_request(request)
        self.assertTrue(self.writer.handle(read)["unchanged"])
        self.assertTrue(self.writer.handle(request)["ok"])
        self.assertEqual("updated-message", self.writer.handle(read)["message_id"])
        self.assertEqual("replacement_read_unavailable", self.writer.handle(read | {"expected_message_id": "foreign-id"})["error_code"])
        self.client.message_id = "later-same-content-save"
        self.assertEqual("gmail_changed_by_user", self.writer.handle(read)["error_code"])
        self.assertEqual("gmail_changed_by_user", self.writer.handle(request)["error_code"])
        self.assertEqual("updated-message", self.status()["message_id"])
        self.assertEqual([("update", "draft-1")], self.client.mutations)

    def test_stage_replacement_reconcile_ignores_completed_previous_request(self):
        first = self.replacement_request()
        m2 = self.writer.handle(first)
        self.assertTrue(m2["ok"], m2)
        second = first | {"subject": "Another revision", "fingerprint": "b" * 64,
                          "expected_content_sha256": m2["content_sha256"], "expected_message_id": m2["message_id"]}
        read = self.replacement_read_request(second)
        unchanged = self.writer.handle(read)
        self.assertTrue(unchanged["unchanged"])
        self.assertEqual((m2["message_id"], m2["content_sha256"]),
                         (unchanged["message_id"], unchanged["content_sha256"]))
        self.assertEqual([("update", "draft-1")], self.client.mutations)
        self.client.message_id = "user-save"
        self.assertEqual("gmail_changed_by_user", self.writer.handle(read)["error_code"])

    def text_edit_requests(self, body=None):
        self.client = TextEditClient()
        sentence = "Die Schwachstelle ist bestätigt."
        bundle_sentence = "Die Cross-Site-Scripting-Lücken sind bestätigt."
        self.request["body"] = body if body is not None else f"Hallo,\n\n  {sentence}  Bleibt.\n\n{bundle_sentence}\n  Schluss."
        self.rehash()
        created = self.writer.handle(self.request)
        self.assertTrue(created["ok"], created)
        read = {key: self.request[key] for key in ("version", "account", "case_key", "attempt_id", "content_sha256")} | {
            "operation": "read_draft", "draft_id": created["draft_id"], "message_id": created["message_id"],
            "remove_exact": [sentence, bundle_sentence],
        }
        raw_hash = hashlib.sha256(base64.urlsafe_b64decode(self.client.drafts["draft-1"]["message"]["raw"])).hexdigest()
        replace = {key: self.request[key] for key in ("version", "account", "case_key", "recipient", "subject")} | {
            "operation": "replace", "origin": "manual", "draft_id": created["draft_id"],
            "body": "Hallo,\n\n   Bleibt.\n\n\n  Schluss.",
            "expected_content_sha256": self.request["content_sha256"],
            "text_edit": {key: read[key] for key in ("attempt_id", "message_id", "remove_exact")} | {"raw_sha256": raw_hash},
        }
        self.client.events.clear()
        return read, replace

    def test_text_edit_reads_without_mutation_then_creates_verifies_deletes_and_journals(self):
        read, replace = self.text_edit_requests()
        original = self.client.drafts["draft-1"]
        result = self.writer.handle(read)
        self.assertEqual(("DRAFT", self.request["body"], replace["text_edit"]["raw_sha256"]),
                         (result["status"], result["body"], result["raw_sha256"]))
        self.assertEqual([("read", "draft-1")], self.client.events)
        self.assertEqual("invalid_request", self.writer.handle(replace | {"origin": "auto"})["error_code"])
        self.assertEqual("invalid_text_edit", self.writer.handle(replace | {"body": "Unexpected text"})["error_code"])
        self.client.events.clear()
        result = self.writer.handle(replace)
        self.assertTrue(result["ok"], result)
        self.assertEqual(("draft-2", "message-2"), (result["draft_id"], result["message_id"]))
        self.assertEqual([("read", "draft-1"), ("create", "draft-2"), ("read", "draft-1"), ("read", "draft-2"),
                          ("read", "draft-1"), ("read", "draft-2"), ("read", "draft-1"), ("read", "draft-2"),
                          ("delete", "draft-1"), ("read", "draft-2")], self.client.events)
        old_raw, old_headers, _, _ = bridge.text_edit_mime(original)
        _, new_headers, _, mail = bridge.text_edit_mime(self.client.drafts["draft-2"])
        self.assertEqual(old_headers, new_headers)
        self.assertEqual(replace["body"].encode(), mail.get_payload(decode=True))
        row = self.writer.ledger.get(read["account"], read["case_key"])
        self.assertEqual(replace["body"], row["body"])
        entry = self.writer.ledger.replacement(row)
        old = json.loads(entry["old_receipt"])
        self.assertEqual(("draft-1", "message-1", hashlib.sha256(old_raw).hexdigest()),
                         (old["draft_id"], old["message_id"], old["text_edit"]["raw_sha256"]))
        self.assertEqual((result["old_body_sha256"], result["body_sha256"]),
                         (old["text_edit"]["old_body_sha256"], old["text_edit"]["body_sha256"]))
        self.client.events.clear()
        self.assertEqual(self.request["body"], self.writer.handle(read)["body"])
        self.assertTrue(self.writer.handle(replace)["reused"])
        self.assertEqual([("read", "draft-2"), ("read", "draft-2")], self.client.events)

    def exact_replacement_requests(self):
        self.request["body"] = "Grüße \t\nOld sentence.  Keep.\nEnd.\n"
        self.rehash()
        replace = self.replacement_request()
        self.client.tracking.draft = lambda draft_id, *, raw=False: self.client.read(draft_id)
        pairs = [["Old sentence.", "New sentence.\r\nStill here."], ["End.", "Done."], ["Absent.", "Unused."]]
        read = {key: self.request[key] for key in ("version", "account", "case_key", "attempt_id", "content_sha256")} | {
            "operation": "read_draft", "draft_id": self.client.draft_id, "message_id": self.client.message_id,
            "replace_exact": pairs,
        }
        del replace["fingerprint"]
        replace |= {"subject": self.request["subject"], "body": "Grüße \t\nNew sentence.\r\nStill here.  Keep.\nDone.\n",
                    "in_place_only": True, "expected_message_id": read["message_id"],
                    "text_edit": {key: read[key] for key in ("attempt_id", "message_id", "replace_exact")}
                    | {"raw_sha256": hashlib.sha256(self.client.raw).hexdigest()}}
        return read, replace

    def test_exact_replacement_updates_same_draft_and_commits_only_byte_equal_readback(self):
        read, replace = self.exact_replacement_requests()
        _, old_headers, _, _ = bridge.text_edit_mime(self.client.read("draft-1"))
        preview = self.writer.handle(read)
        self.assertEqual(self.request["body"], preview["body"])
        self.assertEqual(replace["text_edit"]["raw_sha256"], preview["raw_sha256"])
        self.assertEqual([], self.client.mutations)
        receipt = self.writer.handle(replace)
        self.assertTrue(receipt["ok"], receipt)
        self.assertEqual(("draft-1", "updated-message"), (receipt["draft_id"], receipt["message_id"]))
        _, headers, _, mail = bridge.text_edit_mime(self.client.read("draft-1"))
        self.assertEqual(old_headers, headers)
        self.assertEqual(replace["body"].encode(), mail.get_payload(decode=True))
        row = self.writer.ledger.get(read["account"], read["case_key"])
        self.assertEqual((self.request["fingerprint"], receipt["content_sha256"], "updated-message", replace["body"]),
                         (row["fingerprint"], row["content_sha256"], row["verified_message_id"], row["body"]))
        entry = self.writer.ledger.replacement(row)
        audit = json.loads(entry["old_receipt"])["text_edit"]
        self.assertEqual(("done", "draft-1", "draft-1"), (entry["phase"], entry["old_draft_id"], entry["draft_id"]))
        self.assertEqual(hashlib.sha256(self.request["body"].encode()).hexdigest(), audit["old_body_sha256"])
        self.assertEqual(hashlib.sha256(replace["body"].encode()).hexdigest(), audit["body_sha256"])
        self.assertEqual("gmail_text_edit_replay", self.reconcile()["error_code"])
        self.assertEqual("gmail_text_edit_replay", self.track()["error_code"])
        self.assertEqual("exists", self.track(content_sha256=row["content_sha256"])["state"])
        self.assertEqual("updated-message", self.sync()["receipts"][0]["replacement_message_id"])
        self.assertEqual(self.request["body"], self.writer.handle(read)["body"])
        self.assertTrue(self.writer.handle(replace)["reused"])
        self.assertEqual([("update", "draft-1")], self.client.mutations)

    def test_exact_replacement_rejects_unsafe_requests_before_put(self):
        read, replace = self.exact_replacement_requests()
        for key in ("in_place_only", "expected_message_id"):
            incomplete = {name: value for name, value in replace.items() if name != key}
            self.assertEqual("invalid_request", self.writer.handle(incomplete)["error_code"])
        self.assertEqual("invalid_request", self.writer.handle(replace | {"expected_message_id": "elsewhere"})["error_code"])
        for change in ({"body": replace["body"] + " "}, {"subject": "Other subject"},
                       {"text_edit": replace["text_edit"] | {"replace_exact": [["e", "x"]]}},
                       {"text_edit": replace["text_edit"] | {"replace_exact": [["Old", "New"], ["Old sentence.", "X"]]}},
                       {"text_edit": replace["text_edit"] | {"replace_exact": [["Absent sentence.", "New."]]}}):
            self.assertEqual("invalid_text_edit", self.writer.handle(replace | change)["error_code"])
        self.client.sent_in_thread = True
        self.assertEqual("already_sent", self.writer.handle(read)["error_code"])
        self.assertEqual("already_sent", self.writer.handle(replace)["error_code"])
        self.client.sent_in_thread = False
        self.client.before_revision_read = lambda: setattr(self.client, "message_id", "user-save")
        self.assertEqual("gmail_changed_by_user", self.writer.handle(replace)["error_code"])
        self.assertEqual([], self.client.mutations)

    def test_exact_replacement_unsupported_update_closes_journal_without_fallback(self):
        read, replace = self.exact_replacement_requests()
        original_raw = self.client.raw
        self.client.update_error = bridge.GmailHttpError(http_error(405, "badRequest"), code="update_unsupported")
        receipt = self.writer.handle(replace)
        self.assertEqual(("rejected", "update_unsupported", False),
                         (receipt["state"], receipt["error_code"], receipt["replacement_pending"]))
        row = self.writer.ledger.get(read["account"], read["case_key"])
        self.assertEqual(read["content_sha256"], row["content_sha256"])
        self.assertIsNone(self.writer.ledger.replacement(row, pending_only=True))
        self.assertEqual(original_raw, self.client.raw)
        self.assertEqual([("update", "draft-1")], self.client.mutations)

    def test_exact_replacement_readback_mismatch_never_adopts_or_updates_again(self):
        read, replace = self.exact_replacement_requests()
        old = self.writer.ledger.get(read["account"], read["case_key"])
        original_update = self.client.update

        def update_with_mismatch(draft_id, raw):
            message_id = original_update(draft_id, raw)
            # A content header changed, even though the body and decoded subject still match.
            self.client.raw = self.client.raw.replace(b'charset="utf-8"', b'charset="utf-8"; format=flowed')
            return message_id

        self.client.update = update_with_mismatch
        self.assertEqual("verification_failed", self.writer.handle(replace)["error_code"])
        entry = self.writer.ledger.replacement(old, pending_only=True)
        self.assertEqual("text_updated", entry["phase"])
        for mismatch in ("headers", "body", "message_id"):
            if mismatch == "body":
                self.client.raw = encode(replace["recipient"], replace["subject"], replace["body"] + " ")
            elif mismatch == "message_id":
                self.client.raw = encode(replace["recipient"], replace["subject"], replace["body"])
                self.client.message_id = "operator-revision"
            self.assertEqual("gmail_changed_by_user", self.writer.handle(replace)["error_code"])
            self.assertEqual(old, self.writer.ledger.get(read["account"], read["case_key"]))
            self.assertEqual(entry, self.writer.ledger.replacement(old, pending_only=True))
        self.assertEqual([("update", "draft-1")], self.client.mutations)

    def test_exact_replacement_recovers_acknowledged_put_with_regenerated_transport_headers(self):
        read, replace = self.exact_replacement_requests()
        with patch.object(self.writer, "_verify_exact_text_readback", side_effect=bridge.VerificationError("old_readback")):
            self.assertEqual("verification_failed", self.writer.handle(replace)["error_code"])
        self.client.raw = b"Message-ID: <regenerated@example.invalid>\r\n" + self.client.raw
        row = self.writer.ledger.get(read["account"], read["case_key"])
        entry = self.writer.ledger.replacement(row, pending_only=True)
        self.assertEqual("text_updated", entry["phase"])
        self.assertEqual("replacement_pending", self.track()["error_code"])

        with patch.object(self.writer, "client_factory") as client_factory:
            preview = self.writer.handle(read | {"replace_exact": list(reversed(read["replace_exact"]))})
            self.assertTrue(preview["ok"], preview)
            self.assertTrue(preview["reused"])
            self.assertEqual(self.request["body"], preview["body"])
            self.assertEqual(hashlib.sha256(replace["body"].encode()).hexdigest(), preview["target_body_sha256"])
            self.assertEqual("replacement_pending", self.writer.handle(read | {"replace_exact": read["replace_exact"][:-1]})["error_code"])
            self.assertEqual("replacement_pending", self.writer.handle(replace | {"body": replace["body"] + " "})["error_code"])
            client_factory.assert_not_called()
        self.assertEqual(entry, self.writer.ledger.replacement(row, pending_only=True))
        receipt = self.writer.handle(replace)
        self.assertTrue(receipt["ok"], receipt)
        self.assertTrue(receipt["reused"])
        self.assertEqual(("draft-1", "updated-message", preview["target_body_sha256"]),
                         (receipt["draft_id"], receipt["message_id"], receipt["body_sha256"]))
        updated = self.writer.ledger.get(read["account"], read["case_key"])
        self.assertEqual((replace["body"], receipt["content_sha256"], receipt["message_id"]),
                         (updated["body"], updated["content_sha256"], updated["message_id"]))
        self.assertIsNone(self.writer.ledger.replacement(updated, pending_only=True))
        self.assertEqual("done", self.writer.ledger.replacement(updated)["phase"])
        self.assertEqual("updated-message", self.sync()["receipts"][0]["replacement_message_id"])
        self.assertEqual(preview["target_body_sha256"], self.writer.handle(read)["target_body_sha256"])
        self.assertTrue(self.writer.handle(replace)["reused"])
        self.assertEqual([("update", "draft-1")], self.client.mutations)

    def test_exact_replacement_retries_once_if_the_original_revision_is_still_present(self):
        for acknowledged in (False, True):
            with self.subTest(acknowledged=acknowledged):
                self.request["attempt_id"] = str(uuid.uuid4())
                self.request["case_key"] = hashlib.sha256(str(acknowledged).encode()).hexdigest()
                read, replace = self.exact_replacement_requests()

                def put_leaving_original_visible(draft_id, raw):
                    self.client.mutations.append(("update", draft_id))
                    if not acknowledged:
                        raise bridge.BridgeError("uncertain")
                    return "updated-message"

                with patch.object(self.client, "update", side_effect=put_leaving_original_visible), patch.object(bridge.time, "sleep"):
                    code = "replacement_read_unavailable" if acknowledged else "uncertain"
                    self.assertEqual(code, self.writer.handle(replace)["error_code"])
                row = self.writer.ledger.get(read["account"], read["case_key"])
                entry = self.writer.ledger.replacement(row, pending_only=True)
                self.assertEqual("text_updated" if acknowledged else "text_updating", entry["phase"])
                self.assertTrue(self.writer.handle(read)["reused"])
                # Even the original Gmail ID cannot authorize writing over changed bytes.
                original_raw = self.client.raw
                self.client.raw = b"Date: Sat, 28 Nov 2026 12:00:00 +0000\r\n" + original_raw
                self.assertEqual("gmail_changed_by_user", self.writer.handle(replace)["error_code"])
                self.assertEqual([("update", "draft-1")], self.client.mutations)
                self.client.raw = original_raw
                receipt = self.writer.handle(replace)
                self.assertTrue(receipt["ok"], receipt)
                self.assertTrue(receipt["reused"])
                self.assertTrue(self.writer.handle(replace)["reused"])
                self.assertEqual([("update", "draft-1")] * 2, self.client.mutations)

    def test_exact_replacement_recovers_lost_put_response_without_second_put(self):
        read, replace = self.exact_replacement_requests()
        self.client.lose_update_response = True
        self.assertEqual("uncertain", self.writer.handle(replace)["error_code"])
        self.assertEqual("replacement_pending", self.reconcile()["error_code"])
        preview = self.writer.handle(read)
        self.assertTrue(preview["reused"])
        self.assertEqual(self.request["body"], preview["body"])
        receipt = self.writer.handle(replace)
        self.assertTrue(receipt["ok"], receipt)
        self.assertTrue(receipt["reused"])
        self.assertEqual("updated-message", receipt["message_id"])
        self.assertEqual([("update", "draft-1")], self.client.mutations)

    def test_text_edit_readback_mismatch_keeps_original_and_blocks_another_replacement(self):
        for mismatch in ("body", "header", "message_id"):
            with self.subTest(mismatch=mismatch):
                self.request["case_key"] = hashlib.sha256(mismatch.encode()).hexdigest()
                self.request["attempt_id"] = str(uuid.uuid4())
                read, replace = self.text_edit_requests()
                original = self.client.drafts["draft-1"]

                def corrupt(stored):
                    if stored["id"] != "draft-2":
                        return stored
                    message = stored["message"]
                    if mismatch == "message_id":
                        return stored | {"message": message | {"id": "unexpected-message"}}
                    raw, headers, payload, _ = bridge.text_edit_mime(stored)
                    altered = (headers + b"Y2hhbmdlZA==" if mismatch == "body"
                               else headers.replace(b"X-Fixture:", b"Cc: changed@example.invalid\r\nX-Fixture:") + payload)
                    self.assertNotEqual(raw, altered)
                    return stored | {"message": message | {"raw": base64.urlsafe_b64encode(altered).decode("ascii")}}

                self.client.transform = corrupt
                result = self.writer.handle(replace)
                self.assertFalse(result["ok"], result)
                self.assertEqual(original, self.client.drafts["draft-1"])
                self.assertNotIn(("delete", "draft-1"), self.client.events)
                self.assertEqual(("draft-1", "message-1", read["content_sha256"]),
                                 tuple(self.status()[key] for key in ("draft_id", "message_id", "content_sha256")))
                self.assertTrue(self.writer.handle(read)["reused"])
                replay = self.writer.handle(replace)
                self.assertEqual(("uncertain", "gmail_changed_by_user"), (replay["state"], replay["error_code"]))
                self.assertEqual(2, self.client.create_calls)

    def test_text_edit_keeps_original_if_operator_discards_replacement_during_final_original_read(self):
        read, replace = self.text_edit_requests()
        original = self.client.drafts["draft-1"]
        original_reads = 0

        def discard_replacement(stored):
            nonlocal original_reads
            if stored["id"] == "draft-1":
                original_reads += 1
                if original_reads == 4:
                    self.client.events.append(("operator-discard", "draft-2"))
                    del self.client.drafts["draft-2"]
            return stored

        self.client.transform = discard_replacement
        result = self.writer.handle(replace)
        self.assertEqual("draft_missing", result["error_code"])
        self.assertEqual([("read", "draft-1"), ("operator-discard", "draft-2"), ("read", "draft-2")],
                         self.client.events[-3:])
        self.assertEqual({"draft-1": original}, self.client.drafts)
        self.assertEqual("draft-1", self.status()["draft_id"])
        row = self.writer.ledger.get(read["account"], read["case_key"], read["attempt_id"])
        self.assertIsNone(self.writer.ledger.replacement(row, pending_only=True))

    def test_text_edit_retries_a_transient_replacement_read_in_the_same_run(self):
        for status in (429, 503, "timeout"):
            with self.subTest(status=status):
                self.request["case_key"] = hashlib.sha256(str(status).encode()).hexdigest()
                self.request["attempt_id"] = str(uuid.uuid4())
                _, replace = self.text_edit_requests()

                def fail_once(stored):
                    if stored["id"] == "draft-2":
                        self.client.transform = lambda draft: draft
                        if status == "timeout":
                            raise TimeoutError()
                        raise bridge.GmailHttpError(http_error(status, {}, "2" if status == 429 else None))
                    return stored

                self.client.transform = fail_once
                with patch.object(bridge.time, "sleep") as sleep, patch("sys.stderr", new_callable=StringIO):
                    result = self.writer.handle(replace)
                sleep.assert_called_once_with(2 if status == 429 else 1)
                self.assertTrue(result["ok"], result)
                self.assertEqual({"draft-2"}, set(self.client.drafts))
                self.assertEqual(2, self.client.create_calls)
                self.assertEqual(1, self.client.events.count(("delete", "draft-1")))

    def test_text_edit_rechecks_original_after_backoff_on_the_last_read_before_delete(self):
        _, replace = self.text_edit_requests()
        replacement_reads = 0

        def rate_limit_final_read(stored):
            nonlocal replacement_reads
            if stored["id"] == "draft-2":
                replacement_reads += 1
                if replacement_reads == 3:
                    raise bridge.GmailHttpError(http_error(429, {}))
            return stored

        def change_original(_):
            self.client.drafts["draft-1"]["message"]["id"] = "operator-message"

        self.client.transform = rate_limit_final_read
        with patch.object(bridge.time, "sleep", side_effect=change_original), patch("sys.stderr", new_callable=StringIO):
            result = self.writer.handle(replace)
        self.assertEqual("gmail_changed_by_user", result["error_code"])
        self.assertEqual({"draft-1", "draft-2"}, set(self.client.drafts))
        self.assertNotIn(("delete", "draft-1"), self.client.events)
        self.assertEqual([("read", "draft-2"), ("read", "draft-1")], self.client.events[-2:])

    def test_text_edit_resumes_text_created_after_exhausting_readback_retries(self):
        for route in ("textedit", "replace", "track", "reconcile"):
            for discarded in (False, True):
                with self.subTest(route=route, discarded=discarded):
                    self.request["case_key"] = hashlib.sha256(f"{route}-{discarded}".encode()).hexdigest()
                    self.request["attempt_id"] = str(uuid.uuid4())
                    read, replace = self.text_edit_requests()

                    def rate_limited(stored):
                        if stored["id"] == "draft-2":
                            raise bridge.GmailHttpError(http_error(429, {}))
                        return stored

                    self.client.transform = rate_limited
                    with patch.object(bridge.time, "sleep") as sleep, patch("sys.stderr", new_callable=StringIO):
                        blocked = self.writer.handle(replace)
                    self.assertEqual([((1,), {}), ((2,), {})], sleep.call_args_list)
                    self.assertEqual("gmail_rate_limited", blocked["error_code"])
                    row = self.writer.ledger.get(read["account"], read["case_key"], read["attempt_id"])
                    self.assertEqual("text_created", self.writer.ledger.replacement(row, pending_only=True)["phase"])
                    original = self.client.drafts["draft-1"]

                    self.client.transform = lambda draft: draft
                    if discarded:
                        del self.client.drafts["draft-2"]
                    self.writer = bridge.Coordinator(self.root, read["account"], self.root / "receipts",
                        client_factory=lambda: self.client, helper_receipt_dir=self.root / "helper", mx_resolver=self.mx)
                    self.client.events.clear()
                    if route == "textedit":
                        self.assertTrue(self.writer.handle(read)["reused"])
                        result = self.writer.handle(replace)
                    elif route == "replace":
                        ordinary = {key: value for key, value in replace.items() if key != "text_edit"}
                        result = self.writer.handle(ordinary | {"body": "Different replacement"})
                    elif route == "track":
                        result = self.track()
                    else:
                        result = self.reconcile()

                    if discarded:
                        self.assertEqual("draft_missing", result["error_code"])
                        self.assertEqual({"draft-1": original}, self.client.drafts)
                        self.assertEqual("draft-1", self.status()["draft_id"])
                    else:
                        if route != "textedit":
                            self.assertEqual("gmail_text_edit_replay", result["error_code"])
                            self.assertTrue(result["text_edit_recovery"])
                            self.assertEqual("gmail_text_edit_replay", self.reconcile()["error_code"])
                            self.assertTrue(self.writer.handle(read)["reused"])
                            result = self.writer.handle(replace)
                        self.assertTrue(result["ok"], result)
                        self.assertEqual({"draft-2"}, set(self.client.drafts))
                        self.assertEqual("draft-2", self.status()["draft_id"])
                    self.assertEqual(2, self.client.create_calls)
                    self.assertEqual(int(not discarded), self.client.events.count(("delete", "draft-1")))
                    self.assertIsNone(self.writer.ledger.replacement(row, pending_only=True))

    def test_text_edit_marks_additional_draft_if_original_changes_before_delete(self):
        for change, replacement_read in (("body", 1), ("message_id", 1), ("body", 2)):
            with self.subTest(change=change, replacement_read=replacement_read):
                self.request["case_key"] = hashlib.sha256(f"{change}-{replacement_read}".encode()).hexdigest()
                self.request["attempt_id"] = str(uuid.uuid4())
                read, replace = self.text_edit_requests()
                remaining_reads = replacement_read

                def change_original_after_readback(stored):
                    nonlocal remaining_reads
                    if stored["id"] == "draft-2":
                        remaining_reads -= 1
                    if remaining_reads == 0:
                        original = self.client.drafts["draft-1"]["message"]
                        if change == "body":
                            _, headers, _, _ = bridge.text_edit_mime(self.client.drafts["draft-1"])
                            original["raw"] = base64.urlsafe_b64encode(headers + base64.b64encode(b"Operator edit")).decode()
                        else:
                            original["id"] = "operator-message"
                        self.client.transform = lambda draft: draft
                    return stored

                self.client.transform = change_original_after_readback
                self.assertEqual("gmail_changed_by_user", self.writer.handle(replace)["error_code"])
                expected = [("read", "draft-1"), ("create", "draft-2"), ("read", "draft-1")]
                expected += [("read", "draft-2"), ("read", "draft-1")] * replacement_read
                self.assertEqual(expected, self.client.events)
                self.assertEqual({"draft-1", "draft-2"}, set(self.client.drafts))
                row = self.writer.ledger.get(read["account"], read["case_key"])
                self.assertEqual(("draft-1", "message-1", read["content_sha256"]),
                                 (row["draft_id"], row["message_id"], row["content_sha256"]))
                self.assertIsNone(self.writer.ledger.replacement(row, pending_only=True))
                with self.writer.ledger.connect() as db:
                    entry = db.execute("SELECT * FROM gmail_replacement WHERE attempt_id=?", (row["attempt_id"],)).fetchone()
                self.assertEqual(("done", None), (entry["phase"], entry["draft_id"]))
                self.assertEqual({"draft_id": "draft-2", "message_id": "message-2", "reason": "gmail_changed_by_user"},
                                 json.loads(entry["old_receipt"])["text_edit"]["additional_draft"])

    def test_text_edit_preserves_both_drafts_if_replacement_changes_after_readback(self):
        for change in ("recipient", "subject", "body", "mime", "message_id"):
            with self.subTest(change=change):
                self.request["case_key"] = hashlib.sha256(change.encode()).hexdigest()
                self.request["attempt_id"] = str(uuid.uuid4())
                read, replace = self.text_edit_requests()
                original = self.client.drafts["draft-1"]

                def change_after_readback(stored):
                    if stored["id"] == "draft-2":
                        message = stored["message"].copy()
                        raw, headers, payload, _ = bridge.text_edit_mime(stored)
                        if change == "message_id":
                            message["id"] = "operator-message"
                        else:
                            changed = {
                                "recipient": raw.replace(b"To: security@example.invalid", b"To: changed@example.invalid"),
                                "subject": headers.replace(b"Subject:", b"Subject: Changed ", 1) + payload,
                                "body": headers + base64.b64encode(b"Operator edit"),
                                "mime": raw + b"\r\n",
                            }[change]
                            self.assertNotEqual(raw, changed)
                            message["raw"] = base64.urlsafe_b64encode(changed).decode()
                        self.client.drafts["draft-2"] = stored | {"message": message}
                        self.client.transform = lambda draft: draft
                    return stored

                self.client.transform = change_after_readback
                result = self.writer.handle(replace)
                self.assertFalse(result["ok"], result)
                self.assertFalse(result["safe_to_retry"])
                self.assertEqual(("uncertain", "gmail_changed_by_user"), (result["state"], result["error_code"]))
                self.assertIn("Review it in Gmail", result["error"])
                self.assertEqual(original, self.client.drafts["draft-1"])
                self.assertIn("draft-2", self.client.drafts)
                self.assertNotIn(("delete", "draft-1"), self.client.events)
                row = self.writer.ledger.get(read["account"], read["case_key"])
                self.assertEqual(("uncertain", "draft-1", "message-1", "message-1", read["content_sha256"]),
                                 tuple(row[key] for key in ("state", "draft_id", "message_id", "verified_message_id", "content_sha256")))
                self.assertEqual("text_deleting", self.writer.ledger.replacement(row, pending_only=True)["phase"])
                self.assertEqual([], self.sync()["receipts"])
                self.client.events.clear()
                self.assertFalse(self.writer.handle(replace)["ok"])
                self.assertEqual([], self.client.events)

    def test_text_edit_recovers_text_creating_after_crash_before_storing_the_replacement_id(self):
        for case, entrypoint in (("found", "read"), ("found", "track"), ("absent", "read"), ("absent", "reconcile")):
            with self.subTest(case=case, entrypoint=entrypoint):
                self.request["case_key"] = hashlib.sha256((case + entrypoint).encode()).hexdigest()
                self.request["attempt_id"] = str(uuid.uuid4())
                read, replace = self.text_edit_requests()
                original = self.client.drafts["draft-1"]
                phase = self.writer.ledger.replacement_phase

                def crash(entry, new_phase, *args, **kwargs):
                    if new_phase == "text_created":
                        raise bridge.sqlite3.OperationalError("crash after Gmail create")
                    return phase(entry, new_phase, *args, **kwargs)

                with patch.object(self.writer.ledger, "replacement_phase", side_effect=crash):
                    self.assertEqual("storage_failed", self.writer.handle(replace)["error_code"])
                row = self.writer.ledger.get(read["account"], read["case_key"])
                entry = self.writer.ledger.replacement(row, pending_only=True)
                self.assertEqual(("text_creating", None), (entry["phase"], entry["draft_id"]))
                self.assertEqual({"draft-1", "draft-2"}, set(self.client.drafts))
                if case == "absent":
                    # Gmail never stored the edited copy.
                    del self.client.drafts["draft-2"]
                self.client.events.clear()
                marker = bridge.tracking_marker(row)
                if entrypoint == "read":
                    result = self.writer.handle(read)
                    self.assertEqual(("DRAFT", self.request["body"]), (result["status"], result["body"]), result)
                    self.assertEqual(case == "found", result["reused"])
                    self.assertIn(("find_drafts", marker), self.client.events)
                    if case == "found":
                        self.assertEqual("text_created", self.writer.ledger.replacement(row, pending_only=True)["phase"])
                    result = self.writer.handle(replace)
                    self.assertTrue(result["ok"], result)
                    expected = "draft-2" if case == "found" else "draft-3"
                    self.assertEqual(expected, result["draft_id"])
                    self.assertEqual({expected}, set(self.client.drafts))
                elif entrypoint == "track":
                    self.client.tracking.draft_value = original
                    result = self.track()
                    self.assertEqual(("gmail_text_edit_replay", "draft-1"), (result["error_code"], result["draft_id"]), result)
                    self.assertEqual({"draft-2"}, set(self.client.drafts))
                    row = self.writer.ledger.get(read["account"], read["case_key"])
                    self.assertEqual(("verified_marked", "draft-2"), (row["state"], row["draft_id"]))
                else:
                    result = self.reconcile()
                    self.assertTrue(result["ok"], result)
                    self.assertEqual({"draft-1": original}, self.client.drafts)
                    self.assertNotIn(("delete", "draft-1"), self.client.events)
                    self.assertIsNone(self.writer.ledger.replacement(row, pending_only=True))
                    row = self.writer.ledger.get(read["account"], read["case_key"])
                    self.assertEqual(("verified_marked", "draft-1", "message-1"),
                                     tuple(row[key] for key in ("state", "draft_id", "message_id")))
                    self.assertEqual(["draft-1"], [receipt["draft_id"] for receipt in self.sync()["receipts"]
                                                   if receipt["attempt_id"] == read["attempt_id"]])

    def test_text_edit_restores_original_after_operator_changes_then_discards_verified_replacement(self):
        read, replace = self.text_edit_requests()
        original = self.client.drafts["draft-1"]

        def change_after_readback(stored):
            if stored["id"] == "draft-2":
                raw, headers, payload, _ = bridge.text_edit_mime(stored)
                self.client.drafts["draft-2"] = stored | {"message": stored["message"] | {
                    "raw": base64.urlsafe_b64encode(headers + base64.b64encode(b"Operator edit")).decode()}}
                self.client.transform = lambda draft: draft
            return stored

        self.client.transform = change_after_readback
        result = self.writer.handle(replace)
        self.assertEqual(("uncertain", "gmail_changed_by_user"), (result["state"], result["error_code"]))
        self.assertEqual("text_deleting", self.writer.ledger.replacement(
            self.writer.ledger.get(read["account"], read["case_key"]), pending_only=True)["phase"])
        # Still changed, not discarded: nothing is restored.
        self.assertEqual("draft_not_verified", self.writer.handle(read)["error_code"])
        self.assertEqual("uncertain", self.writer.ledger.get(read["account"], read["case_key"])["state"])

        self.client.events.append(("operator-discard", "draft-2"))
        del self.client.drafts["draft-2"]
        self.client.tracking.draft_value = original
        self.assertEqual("exists", self.track()["state"])
        row = self.writer.ledger.get(read["account"], read["case_key"])
        self.assertEqual(("verified_marked", None, "draft-1", "message-1", "message-1", read["content_sha256"]),
                         tuple(row[key] for key in ("state", "error_code", "draft_id", "message_id",
                                                    "verified_message_id", "content_sha256")))
        self.assertIsNone(self.writer.ledger.replacement(row, pending_only=True))
        with self.writer.ledger.connect() as db:
            entry = db.execute("SELECT * FROM gmail_replacement WHERE attempt_id=?", (row["attempt_id"],)).fetchone()
        self.assertEqual(("done", None), (entry["phase"], entry["draft_id"]))
        self.assertEqual({"draft_id": "draft-2", "message_id": "message-2", "reason": "replacement_discarded"},
                         json.loads(entry["old_receipt"])["text_edit"]["additional_draft"])
        self.assertEqual(["draft-1"], [receipt["draft_id"] for receipt in self.sync()["receipts"]])
        self.assertTrue(self.reconcile()["ok"])
        self.assertEqual({"draft-1": original}, self.client.drafts)

        result = self.writer.handle(read)
        self.assertEqual((self.request["body"], False), (result["body"], result["reused"]))
        result = self.writer.handle(replace)
        self.assertTrue(result["ok"], result)
        self.assertEqual({"draft-3"}, set(self.client.drafts))

    def test_text_edit_rechecks_replacement_after_acknowledged_delete(self):
        _, replace = self.text_edit_requests()
        delete = self.client.delete

        def change_during_delete(draft_id):
            delete(draft_id)
            self.client.drafts["draft-2"]["message"]["id"] = "operator-message"

        with patch.object(self.client, "delete", side_effect=change_during_delete):
            result = self.writer.handle(replace)
        self.assertEqual((False, "uncertain", "gmail_changed_by_user"),
                         (result["ok"], result["state"], result["error_code"]))
        self.assertEqual([("delete", "draft-1"), ("read", "draft-2")], self.client.events[-2:])
        self.assertEqual("operator-message", self.client.drafts["draft-2"]["message"]["id"])
        self.assertEqual(("uncertain", "draft-1", "message-1"),
                         tuple(self.status()[key] for key in ("state", "draft_id", "message_id")))

    def test_text_edit_recovery_refuses_raw_mime_changes_to_the_verified_replacement(self):
        for timing in ("before_recovery", "after_recovery_readback"):
            with self.subTest(timing=timing):
                self.request["case_key"] = hashlib.sha256(timing.encode()).hexdigest()
                self.request["attempt_id"] = str(uuid.uuid4())
                read, replace = self.text_edit_requests()
                with patch.object(self.writer.ledger, "finish_replacement", side_effect=SystemExit):
                    with self.assertRaises(SystemExit):
                        self.writer.handle(replace)
                self.assertNotIn("draft-1", self.client.drafts)
                self.writer = bridge.Coordinator(self.root, read["account"], self.root / "receipts",
                    client_factory=lambda: self.client, helper_receipt_dir=self.root / "helper", mx_resolver=self.mx)
                row = self.writer.ledger.get(read["account"], read["case_key"])
                entry = self.writer.ledger.replacement(row, pending_only=True)
                replacement = self.client.drafts["draft-2"]
                raw, _, _, mail = bridge.text_edit_mime(replacement)
                self.assertEqual(hashlib.sha256(raw).hexdigest(),
                                 json.loads(entry["old_receipt"])["text_edit"]["replacement_raw_sha256"])
                changed = replacement | {"message": replacement["message"] | {
                    "raw": base64.urlsafe_b64encode(raw + b"\r\n").decode()}}
                self.assertEqual(mail.get_payload(decode=True), bridge.text_edit_mime(changed)[3].get_payload(decode=True))

                if timing == "before_recovery":
                    self.client.drafts["draft-2"] = changed
                else:
                    def change_after_readback(stored):
                        self.client.drafts["draft-2"] = changed
                        self.client.transform = lambda draft: draft
                        return stored

                    self.client.transform = change_after_readback

                self.client.events.clear()
                self.assertTrue(self.writer.handle(read)["reused"])
                result = self.writer.handle(replace)
                self.assertEqual((False, "uncertain", "gmail_changed_by_user", True),
                                 (result["ok"], result["state"], result["error_code"], result["reused"]))
                self.assertEqual({"draft-2": changed}, self.client.drafts)
                self.assertEqual(("uncertain", "draft-1", "message-1"),
                                 tuple(self.status()[key] for key in ("state", "draft_id", "message_id")))
                self.assertEqual("text_deleting", self.writer.ledger.replacement(row, pending_only=True)["phase"])
                self.assertTrue(all(action == "read" for action, _ in self.client.events), self.client.events)

    def test_text_edit_recovers_after_delete_before_ledger_commit(self):
        read, replace = self.text_edit_requests()
        with patch.object(self.writer.ledger, "finish_replacement", side_effect=SystemExit):
            with self.assertRaises(SystemExit):
                self.writer.handle(replace)
        self.assertNotIn("draft-1", self.client.drafts)
        self.assertEqual("draft-1", self.status()["draft_id"])
        self.writer = bridge.Coordinator(self.root, read["account"], self.root / "receipts",
            client_factory=lambda: self.client, helper_receipt_dir=self.root / "helper", mx_resolver=self.mx)
        row = self.writer.ledger.get(read["account"], read["case_key"])
        self.assertEqual("text_deleting", self.writer.ledger.replacement(row, pending_only=True)["phase"])
        self.client.events.clear()
        self.mx.reset_mock()
        preview = self.writer.handle(read)
        self.assertEqual(("draft-1", self.request["body"], True), (preview["draft_id"], preview["body"], preview["reused"]))
        self.assertEqual("text_deleting", self.writer.ledger.replacement(row, pending_only=True)["phase"])
        self.assertEqual("replacement_pending", self.writer.handle(replace | {"body": "Other edit"})["error_code"])

        replacement = self.client.drafts.pop("draft-2")
        self.assertEqual("draft_missing", self.writer.handle(replace)["error_code"])
        self.assertEqual("draft-1", self.status()["draft_id"])
        self.assertEqual("text_deleting", self.writer.ledger.replacement(row, pending_only=True)["phase"])
        self.client.drafts["draft-2"] = replacement

        self.client.tracking.messages["message-1"] = {"id": "message-1", "labelIds": ["DRAFT"]}
        self.assertEqual("replacement_read_unavailable", self.writer.handle(replace)["error_code"])
        self.assertEqual("draft-1", self.status()["draft_id"])
        self.client.tracking.messages.clear()

        result = self.writer.handle(replace)
        self.assertTrue(result["ok"], result)
        self.assertTrue(result["reused"])
        self.assertEqual(("draft-2", "message-2"), (result["draft_id"], result["message_id"]))
        self.assertEqual("draft-2", self.status()["draft_id"])
        self.assertIsNone(self.writer.ledger.replacement(row, pending_only=True))
        self.assertEqual("done", self.writer.ledger.replacement(row)["phase"])
        self.assertTrue(self.writer.handle(replace)["reused"])
        self.assertTrue(all(action == "read" for action, _ in self.client.events), self.client.events)
        self.mx.assert_not_called()

    def test_text_edit_recovers_before_delete_only_after_rechecking_original(self):
        read, replace = self.text_edit_requests()
        with patch.object(self.client, "delete", side_effect=SystemExit):
            with self.assertRaises(SystemExit):
                self.writer.handle(replace)
        self.assertIn("draft-1", self.client.drafts)
        self.client.events.clear()
        self.assertTrue(self.writer.handle(read)["ok"])
        self.assertTrue(self.writer.handle(replace)["ok"])
        self.assertEqual([("read", "draft-1"), ("read", "draft-2"), ("read", "draft-1"), ("read", "draft-2"),
                          ("read", "draft-1"), ("read", "draft-2"), ("delete", "draft-1"), ("read", "draft-2")],
                         self.client.events)

    def test_text_edit_refuses_sent_evidence_and_changed_message_id(self):
        read, replace = self.text_edit_requests()
        self.client.sent_in_thread = True
        self.assertEqual("already_sent", self.writer.handle(read)["error_code"])
        self.assertEqual("already_sent", self.writer.handle(replace)["error_code"])
        self.client.sent_in_thread = False
        self.client.tracking.matches = {"same-marker-sent"}
        self.assertEqual("already_sent", self.writer.handle(read)["error_code"])
        self.client.tracking.matches = set()
        message = self.client.drafts["draft-1"]["message"]
        message["labelIds"] = ["DRAFT", "SENT"]
        self.assertEqual("already_sent", self.writer.handle(read)["error_code"])
        message.update(labelIds=["DRAFT"], id="changed-message")
        self.assertEqual("gmail_message_id_mismatch", self.writer.handle(read)["error_code"])
        self.assertEqual(1, self.client.create_calls)

    def test_text_edit_refuses_a_header_edit_since_preview(self):
        read, replace = self.text_edit_requests()
        self.assertTrue(self.writer.handle(read)["ok"])
        draft = self.client.drafts["draft-1"]
        raw, _, _, _ = bridge.text_edit_mime(draft)
        draft["message"]["raw"] = base64.urlsafe_b64encode(b"X-Edited: yes\r\n" + raw).decode("ascii")
        self.assertEqual("gmail_changed_by_user", self.writer.handle(replace)["error_code"])
        self.assertEqual(1, self.client.create_calls)

    def test_text_edit_can_remove_the_entire_body(self):
        read, replace = self.text_edit_requests(body="Die Schwachstelle ist bestätigt.")
        self.assertTrue(self.writer.handle(read)["ok"])
        result = self.writer.handle(replace | {"body": ""})
        self.assertTrue(result["ok"], result)
        _, _, _, mail = bridge.text_edit_mime(self.client.drafts["draft-2"])
        self.assertEqual(b"", mail.get_payload(decode=True))

    def test_text_edit_read_socket_response_can_exceed_receipt_limit(self):
        read, _ = self.text_edit_requests(body="Large verified draft body.\n" * 900)
        path = self.root / "bridge.sock"
        with bridge.Server(str(path), bridge.Handler) as server:
            server.coordinator = self.writer
            replies = []

            def call():
                with socket.socket(socket.AF_UNIX) as connection:
                    connection.settimeout(2)
                    connection.connect(str(path))
                    connection.sendall(json.dumps(read).encode() + b"\n")
                    with connection.makefile("rb") as response:
                        replies.append(response.readline())

            worker = threading.Thread(target=call)
            worker.start()
            server.handle_request()
            worker.join(timeout=3)
            self.assertFalse(worker.is_alive())
        self.assertGreater(len(replies[0]), bridge.MAX_RESPONSE)
        self.assertEqual(self.request["body"], json.loads(replies[0])["body"])
        self.assertEqual(1, self.client.create_calls)

    def test_in_place_only_unsupported_update_releases_the_replacement_ledger(self):
        previous_request = self.replacement_request()
        previous = self.writer.handle(previous_request)
        self.assertTrue(previous["ok"], previous)
        request = previous_request | {"subject": "Erster neuer Betreff", "fingerprint": "e" * 64,
                                      "expected_message_id": previous["message_id"],
                                      "expected_content_sha256": previous["content_sha256"]}
        self.client.mutations.clear()
        original = self.client.raw
        for status in (405, 501):
            with self.subTest(status=status):
                self.client.update_error = bridge.GmailHttpError(http_error(status, "badRequest"), code="update_unsupported")
                result = self.writer.handle(request)
                self.assertEqual(("rejected", "update_unsupported"), (result["state"], result["error_code"]))
        self.assertEqual([("update", "draft-1")] * 2, self.client.mutations)
        self.assertEqual(original, self.client.raw)
        row = self.writer.ledger.get(request["account"], request["case_key"])
        self.assertEqual(previous["content_sha256"], row["content_sha256"])
        self.assertIsNone(self.writer.ledger.replacement(row, pending_only=True))
        self.assertTrue(self.track(content_sha256=previous["content_sha256"])["ok"])
        self.assertEqual(previous["message_id"], self.sync()["receipts"][0]["replacement_message_id"])
        self.assertTrue(self.writer.handle(previous_request)["reused"])

        self.client.update_error = None
        later = self.writer.handle(request | {"subject": "Anderer Betreff", "fingerprint": "f" * 64})
        self.assertTrue(later["ok"], later)
        self.assertEqual("draft-1", later["draft_id"])
        self.assertNotEqual(row["content_sha256"], later["content_sha256"])
        self.assertEqual([("update", "draft-1")] * 3, self.client.mutations)

    def test_replace_keeps_user_edits_to_recipient_subject_or_body(self):
        request = self.replacement_request()
        changes = {
            "recipient": "changed@example.invalid",
            "subject": "Geänderter Betreff",
            "body": "Die bestätigte Fundstelle wurde ergänzt.",
        }
        for field, value in changes.items():
            with self.subTest(field=field):
                content = {key: self.request[key] for key in changes} | {field: value}
                edited = self.client.raw = encode(**content)
                self.assertEqual("gmail_changed_by_user", self.writer.handle(request)["error_code"])
                self.assertEqual(edited, self.client.raw)
                self.assertEqual([], self.client.mutations)
                row = self.writer.ledger.get(request["account"], request["case_key"])
                self.assertEqual(self.request["content_sha256"], row["content_sha256"])
                self.assertIsNone(self.writer.ledger.replacement(row))

    def test_user_changes_are_never_adopted_and_block_replace_and_delete(self):
        replace = self.replacement_request()
        delete = self.delete_request_for_current_draft()
        original = self.client.raw
        attachment = BytesParser(policy=SMTP).parsebytes(original)
        attachment.add_attachment(b"fixture", maintype="application", subtype="octet-stream", filename="fixture.bin")
        alternative = BytesParser(policy=SMTP).parsebytes(original)
        alternative.add_alternative("<p>Die bestätigte Fundstelle</p>", subtype="html")
        changes = {
            "From": b"From: alternate@example.invalid\r\n" + original,
            "empty From": b"From:\r\n" + original,
            "Cc": b"Cc: copy@example.invalid\r\n" + original,
            "Bcc": b"Bcc: copy@example.invalid\r\n" + original,
            "Reply-To": b"Reply-To: reply@example.invalid\r\n" + original,
            "attachment": attachment.as_bytes(),
            "HTML alternative": alternative.as_bytes(),
            "single-part attachment": b"Content-Disposition: attachment; filename=fixture.txt\r\n" + original,
        }
        for field, edited in changes.items():
            with self.subTest(field=field):
                self.client.raw = edited
                self.client.message_id = "user-revision"
                self.client.tracking.draft_value = self.client.read("draft-1")
                for result in (self.reconcile(), self.track(), self.writer.handle(replace), self.writer.handle(delete)):
                    self.assertEqual("gmail_changed_by_user", result.get("error_code"))
                row = self.writer.ledger.get(replace["account"], replace["case_key"])
                self.assertEqual(("created-1", "created-1", ""), (row["message_id"], row["verified_message_id"], row["draft_from"]))
                self.assertEqual("draft-1", self.client.draft_id)
                self.assertEqual(edited, self.client.raw)
                self.assertEqual([], self.client.mutations)

    def test_legacy_user_sender_edit_blocks_both_mutations_even_when_recorded_id_matches(self):
        replace = self.replacement_request()
        delete = self.delete_request_for_current_draft()
        self.client.raw = b"From: alternate@example.invalid\r\n" + self.client.raw
        self.client.message_id = "old-tracked-revision"
        with self.writer.ledger.connect() as db:
            db.execute("UPDATE gmail_attempt SET verified_message_id=NULL,draft_from=NULL,message_id=?", (self.client.message_id,))
        for request in (replace, delete):
            self.assertEqual("gmail_changed_by_user", self.writer.handle(request)["error_code"])
        self.assertEqual([], self.client.mutations)

    def test_sent_from_value_is_pinned_before_create_and_reused_for_replacement(self):
        replace = self.replacement_request(create=False)
        sender = "Writer <writer@example.invalid>"
        self.client.encode = lambda recipient, subject, body: f"From: {sender}\r\n".encode() + encode(recipient, subject, body)
        self.client.before_create = lambda: self.assertEqual(sender, self.writer.ledger.get(
            self.request["account"], self.request["case_key"])["draft_from"])
        self.assertTrue(self.writer.handle(self.request)["ok"])
        self.client.encode = encode
        self.assertTrue(self.writer.handle(replace)["ok"])
        self.assertEqual(sender, self.writer.ledger.get(replace["account"], replace["case_key"])["draft_from"])
        self.assertEqual(sender, str(BytesParser(policy=SMTP).parsebytes(self.client.raw)["From"]))

    def test_first_verified_account_sender_is_pinned_and_unchanged_draft_can_be_deleted(self):
        self.client = ReplacementClient()
        sender = "Writer Name <WRITER@example.invalid>"
        default_from = f"From: {sender}\r\n".encode()
        self.client.before_create = lambda: setattr(self.client, "raw", default_from + self.client.raw)
        self.assertTrue(self.writer.handle(self.request)["ok"])
        self.assertEqual(sender, self.writer.ledger.get(
            self.request["account"], self.request["case_key"])["draft_from"])
        original = self.client.raw
        self.client.raw = original.replace(b"Writer Name", b"Other Name")
        self.assertEqual("gmail_changed_by_user", self.reconcile()["error_code"])
        self.client.raw = original
        self.client.message_id = "same-content-revision"
        self.assertTrue(self.reconcile()["ok"])
        self.assertEqual("same-content-revision", self.writer.ledger.get(
            self.request["account"], self.request["case_key"])["verified_message_id"])
        self.assertTrue(self.writer.handle(self.delete_request_for_current_draft())["ok"])
        self.assertEqual([("create", "draft-1"), ("delete", "draft-1")], self.client.mutations)

    def test_first_readback_requires_one_account_address_when_from_is_present(self):
        cases = {
            "empty": "",
            "foreign": "Writer Name <other@example.invalid>",
            "multiple": "Writer Name <writer@example.invalid>, writer@example.invalid",
        }
        for index, (case, sender) in enumerate(cases.items()):
            with self.subTest(case=case), patch("sys.stderr", new_callable=StringIO) as log:
                request = self.request | {"case_key": f"{index:064x}", "attempt_id": str(uuid.uuid4())}
                self.client.before_create = lambda: setattr(self.client, "raw", f"From: {sender}\r\n".encode() + self.client.raw)
                result = self.writer.handle(request)
                self.assertEqual("verification_failed", result["state"])
                self.assertEqual("verification_failed", result["error_code"])
                self.assertEqual("draft_fixture_123", result["draft_id"])
                row = self.writer.ledger.get(request["account"], request["case_key"])
                self.assertIsNone(row["draft_from"])
                self.assertIsNone(row["message_id"])
                self.assertEqual("verify_failed check=sender\n", log.getvalue())

    def test_replace_detects_save_between_ledger_comparison_and_put(self):
        request = self.replacement_request()
        original = self.client.raw
        self.client.before_revision_read = lambda: setattr(self.client, "message_id", "user-save")
        for _ in range(2):
            self.assertEqual("gmail_changed_by_user", self.writer.handle(request)["error_code"])
            self.assertEqual([], self.client.mutations)
            self.assertEqual(original, self.client.raw)

    def test_delete_detects_save_between_ledger_comparison_and_delete(self):
        request = self.deletion_request()
        self.client.before_revision_read = lambda: setattr(self.client, "message_id", "user-save")
        self.assertEqual("gmail_changed_by_user", self.writer.handle(request)["error_code"])
        self.assertEqual("draft-1", self.client.draft_id)
        self.assertEqual([], self.client.mutations)

    def test_final_content_read_blocks_mutations_even_if_message_id_is_unchanged(self):
        replace = self.replacement_request()
        original = self.client.raw
        self.client.before_revision_read = lambda: setattr(self.client, "raw", b"Cc: copy@example.invalid\r\n" + original)
        self.assertEqual("gmail_changed_by_user", self.writer.handle(replace)["error_code"])
        # Use a second case so the unfinished replacement does not preempt DELETE's checks.
        self.request["case_key"] = "f" * 64
        self.request["attempt_id"] = str(uuid.uuid4())
        delete = self.deletion_request()
        original = self.client.raw
        self.client.before_revision_read = lambda: setattr(self.client, "raw", b"Cc: copy@example.invalid\r\n" + original)
        self.assertEqual("gmail_changed_by_user", self.writer.handle(delete)["error_code"])
        self.assertEqual([], self.client.mutations)

    def test_replace_detects_save_after_put_before_readback(self):
        request = self.replacement_request() | {"expected_message_id": "created-1"}
        update = self.client.update

        def save_after_put(draft_id, raw):
            message_id = update(draft_id, raw)
            self.client.message_id = "user-save"
            return message_id

        self.client.update = save_after_put
        for _ in range(2):
            rejected = self.writer.handle(request)
            self.assertEqual("gmail_changed_by_user", rejected["error_code"])
            self.assertNotIn("replacement_pending", rejected)
            self.assertEqual([("update", "draft-1")], self.client.mutations)
            self.assertEqual(self.request["content_sha256"], self.status()["content_sha256"])
        read = self.replacement_read_request(request)
        self.assertEqual("replacement_in_flight", self.writer.handle(read)["error_code"])
        row = self.writer.ledger.get(request["account"], request["case_key"])
        entry = self.writer.ledger.replacement(row)
        self.assertEqual(("updated", "updated-message"), (entry["phase"], entry["message_id"]))
        self.client.message_id = "updated-message"
        self.assertEqual("updated-message", self.writer.handle(request)["message_id"])
        self.assertEqual("updated-message", self.writer.handle(read)["message_id"])
        self.assertEqual([("update", "draft-1")], self.client.mutations)

    def test_replacement_schema_upgrades_an_existing_ledger(self):
        request = self.replacement_request()
        with self.writer.ledger.connect() as db:
            db.execute("DROP TABLE gmail_replacement")
            db.execute("ALTER TABLE gmail_attempt DROP COLUMN verified_message_id")
            db.execute("ALTER TABLE gmail_attempt DROP COLUMN draft_from")
            db.execute("ALTER TABLE gmail_attempt DROP COLUMN missing_evidence")
            db.execute("DROP INDEX gmail_active_case_v3")
            db.execute("CREATE UNIQUE INDEX gmail_active_case ON gmail_attempt(account,case_key) WHERE state <> 'rejected'")
        self.writer = bridge.Coordinator(self.root, request["account"], self.root / "receipts",
            client_factory=lambda: self.client, helper_receipt_dir=self.root / "helper", mx_resolver=self.mx)
        self.assertEqual(self.request["content_sha256"], self.status()["content_sha256"])
        self.assertTrue(self.writer.handle(request)["ok"])

    def test_replace_stops_if_the_thread_has_a_sent_message_or_the_draft_is_missing(self):
        request = self.replacement_request()
        self.client.sent_in_thread = True
        rejected = self.writer.handle(request)
        self.assertEqual("already_sent", rejected["error_code"])
        self.assertIs(False, rejected["replacement_pending"])
        self.client.draft_id = None
        self.client.tracking.messages["created-1"] = {"id": "created-1", "labelIds": ["SENT"]}
        rejected = self.writer.handle(request)
        self.assertEqual("already_sent", rejected["error_code"])
        self.assertIs(False, rejected["replacement_pending"])
        self.client.tracking.messages.clear()
        self.assertEqual("draft_missing", self.writer.handle(request)["error_code"])
        self.assertEqual([], self.client.mutations)
        self.assertIsNone(self.writer.ledger.replacement(self.writer.ledger.get(request["account"], request["case_key"])))

    def test_replace_requires_a_matching_verified_local_receipt_before_authentication(self):
        request = self.replacement_request(create=False)
        self.assertEqual("draft_not_verified", self.writer.handle(request)["error_code"])
        row = self.writer.ledger.reserve(self.request)
        self.writer.ledger.update(row, "verification_failed", draft_id="draft-1", message_id="created-1")
        self.assertEqual("draft_not_verified", self.writer.handle(request)["error_code"])
        self.writer.ledger.update(row, "verified", draft_id="draft-1", message_id="created-1")
        self.assertEqual("draft_not_verified", self.writer.handle(request | {"draft_id": "other-draft"})["error_code"])
        self.assertEqual("draft_not_verified", self.writer.handle(request | {"case_key": "f" * 64})["error_code"])
        self.assertEqual(0, self.client.auth_calls)

    def test_replace_readback_mismatch_keeps_the_old_receipt_until_verified(self):
        request = self.replacement_request()

        def corrupt(value):
            if value["message"]["id"] == "updated-message":
                value["message"]["raw"] = base64.urlsafe_b64encode(encode(request["recipient"], "Wrong", request["body"])).decode()
            return value

        self.client.transform = corrupt
        self.assertEqual("verification_failed", self.writer.handle(request)["error_code"])
        self.assertEqual(self.request["content_sha256"], self.status()["content_sha256"])
        self.assertEqual("replacement_pending", self.track()["error_code"])
        self.client.transform = lambda value: value
        self.assertTrue(self.writer.handle(request)["ok"])
        self.assertEqual([("update", "draft-1")], self.client.mutations)

    def test_replace_does_not_delete_after_an_uncertain_update(self):
        request = self.replacement_request()
        self.client.lose_update_response = True
        self.assertEqual("uncertain", self.writer.handle(request)["error_code"])
        self.assertTrue(self.writer.handle(request)["ok"])
        self.assertEqual([("update", "draft-1")], self.client.mutations)

    def test_replace_never_resumes_open_legacy_fallbacks(self):
        request = self.replacement_request()
        row = self.writer.ledger.get(request["account"], request["case_key"])
        entry = self.writer.ledger.begin_replacement(row, bridge.validate_request(request, request["account"]), row["message_id"])
        auth_calls = self.client.auth_calls
        for phase in ("deleting", "deleted", "creating", "created"):
            with self.subTest(phase=phase):
                self.writer.ledger.replacement_phase(entry, phase)
                for options in ({}, {"in_place_only": True}, {"subject": "Another request"}):
                    self.assertEqual("legacy_replacement_pending", self.writer.handle(request | options)["error_code"])
                self.assertEqual(phase, self.writer.ledger.replacement(row)["phase"])
        self.assertEqual(auth_calls, self.client.auth_calls)
        self.assertEqual([], self.client.mutations)

    def test_replace_requires_mx_before_gmail_access(self):
        request = self.replacement_request() | {"recipient": "security@new.example.invalid"}
        self.mx.return_value = ["."]
        result = self.writer.handle(request)
        self.assertEqual("recipient_mx_missing", result["error_code"])
        self.assertFalse(result["replacement_pending"])
        self.mx.assert_called_with("new.example.invalid")
        self.assertEqual((1, 1, 1), (self.client.auth_calls, self.client.create_calls, self.client.read_calls))
        self.assertEqual([], self.client.mutations)

    def test_replace_locks_before_auth_and_clients_have_no_send_method(self):
        request = self.replacement_request()
        auth_calls = self.client.auth_calls
        with bridge.file_lock(self.root / ".local/pipeline-gmail.lock"):
            self.assertEqual("busy", self.writer.handle(request)["error_code"])
        self.assertEqual(auth_calls, self.client.auth_calls)
        self.assertEqual([], self.client.mutations)
        for client in (bridge.ReportGenClient, bridge.DraftMutationClient, ReplacementClient):
            self.assertFalse(any("send" in name for name in dir(client)))

    def test_early_replace_rejection_only_clears_the_exact_source_without_an_open_journal(self):
        request = self.replacement_request() | {"in_place_only": True, "expected_message_id": "created-1"}
        auth_calls = self.client.auth_calls
        with bridge.file_lock(self.root / ".local/pipeline-gmail.lock"):
            busy = self.writer.handle(request)
            self.assertEqual("busy", busy["error_code"])
            self.assertIs(False, busy["replacement_pending"])
            self.assertNotIn("replacement_pending", self.writer.handle(request | {"expected_message_id": "other"}))
            self.writer.blocked_until = time.monotonic() + 60
            limited = self.writer.handle(request)
            self.assertEqual("gmail_rate_limited", limited["error_code"])
            self.assertIs(False, limited["replacement_pending"])
            row = self.writer.ledger.get(request["account"], request["case_key"])
            self.writer.ledger.begin_replacement(row, bridge.validate_request(request, request["account"]), row["message_id"])
            self.assertNotIn("replacement_pending", self.writer.handle(request))
            self.writer.blocked_until = 0
            self.assertNotIn("replacement_pending", self.writer.handle(request))
        self.assertEqual(auth_calls, self.client.auth_calls)
        self.assertEqual([], self.client.mutations)

    def test_replace_refuses_to_write_without_thread_read_access(self):
        request = self.replacement_request()
        self.client.tracking.thread = lambda ident: None
        self.assertEqual("replacement_read_unavailable", self.writer.handle(request)["error_code"])
        self.assertEqual([], self.client.mutations)


class ProtocolTests(unittest.TestCase):
    def test_udp_mx_lookup_uses_the_configured_resolver_and_validated_answers(self):
        pointer = b"\xc0\x0c"
        mx = struct.pack("!H", 10) + b"\x02mx" + pointer
        cases = [
            (0x8180, 15, mx, ["mx.example.org"]),
            (0x8180, 15, b"\0\0\0", ["."]),
            (0x8180, 1, b"\xc0\x00\x02\x01", ()),
            (0x8183, None, b"", ()),
            (0x8182, None, b"", OSError),
            (0x8380, None, b"", OSError),
            (0x8180, 15, b"\0\0\xff\xff", OSError),
        ]
        with tempfile.TemporaryDirectory() as directory:
            resolv = Path(directory) / "resolv.conf"
            resolv.write_text("search example.org\nnameserver 192.0.2.53 # fixture\n")
            for flags, kind, data, expected in cases:
                with self.subTest(flags=flags, kind=kind, expected=expected), patch.object(bridge.socket, "socket") as factory:
                    connection = factory.return_value.__enter__.return_value

                    def reply(_):
                        query = connection.send.call_args.args[0]
                        self.assertEqual(b"\x07example\x03org\0\0\x0f\0\x01", query[12:])
                        header = query[:2] + struct.pack("!5H", flags, 1, int(kind is not None), 0, 0)
                        record = pointer + struct.pack("!HHIH", kind, 1, 30, len(data)) + data if kind is not None else b""
                        return header + query[12:] + record

                    connection.recv.side_effect = reply
                    if expected is OSError:
                        with self.assertRaises(OSError):
                            bridge.udp_mx_lookup("example.org", resolv)
                    else:
                        self.assertEqual(expected, bridge.udp_mx_lookup("example.org", resolv))
                    factory.assert_called_once_with(socket.AF_INET, socket.SOCK_DGRAM)
                    connection.connect.assert_called_once_with(("192.0.2.53", 53))
                    self.assertLessEqual(connection.settimeout.call_args.args[0], bridge.MX_TIMEOUT)

            with patch.object(bridge.socket, "socket") as factory:
                factory.return_value.__enter__.return_value.recv.side_effect = TimeoutError()
                with self.assertRaises(OSError):
                    bridge.udp_mx_lookup("example.org", resolv)

    def test_report_gen_refresh_classifies_invalid_grant_before_profile_lookup(self):
        with tempfile.TemporaryDirectory() as directory, patch("sys.stderr", new_callable=StringIO) as log:
            root = Path(directory)
            gmail, sent = MagicMock(), MagicMock()
            gmail.__file__ = str(root / "src/report_gen/gmail.py")
            gmail.token_data.return_value = {}
            gmail.access_token.side_effect = http_error(400, "invalid_grant")
            with patch.object(bridge.importlib, "import_module", side_effect=[gmail, sent]), patch.object(bridge.sys, "path", list(bridge.sys.path)):
                with self.assertRaises(bridge.GmailHttpError) as result:
                    bridge.ReportGenClient(root).authenticate("writer@example.invalid")
            self.assertEqual("gmail_auth_failed", result.exception.code)
            self.assertIn("Gmail OAuth HTTP 400 reason=invalid_grant", log.getvalue())
            sent.SentReadClient.assert_not_called()

    def test_report_gen_force_refresh_uses_the_existing_helper_without_a_cached_token(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            gmail, sent = MagicMock(), MagicMock()
            gmail.__file__ = str(root / "src/report_gen/gmail.py")
            fixture = {"token": object(), "scopes": ["fixture-scope"]}
            gmail.token_data.return_value = fixture
            sent.SentReadClient.return_value.profile.return_value = "writer@example.invalid"
            with patch.object(bridge.importlib, "import_module", side_effect=[gmail, sent]), \
                    patch.object(bridge.sys, "path", list(bridge.sys.path)):
                bridge.ReportGenClient(root).authenticate("writer@example.invalid", force_refresh=True)
            gmail.access_token.assert_called_once_with(gmail.token_data.call_args.args[0], fixture | {"token": None})
            sent.SentReadClient.assert_called_once_with(gmail.access_token.return_value)

    def test_http_diagnostics_include_only_allowed_codes(self):
        for status, detail, expected_code, expected_reason in [
                (400, "invalid_grant", "gmail_auth_failed", "invalid_grant"),
                (401, {"status": "UNAUTHENTICATED"}, "gmail_auth_failed", "UNAUTHENTICATED"),
                (403, {"errors": [{"reason": "insufficientPermissions"}]}, "gmail_permission_denied", "insufficientPermissions"),
                (503, {"errors": [{"reason": "PRIVATE_SECRET"}], "status": "UNAVAILABLE"}, "gmail_http_503", "UNAVAILABLE")]:
            with self.subTest(status=status), patch("sys.stderr", new_callable=StringIO) as log:
                with self.assertRaises(bridge.GmailHttpError) as result:
                    with bridge.gmail_errors(oauth=status == 400):
                        try:
                            raise http_error(status, detail)
                        except HTTPError:
                            raise RuntimeError("PRIVATE_ERROR") from None
                self.assertEqual(expected_code, result.exception.code)
                self.assertIn(f"HTTP {status} reason={expected_reason} error_code={expected_code}", log.getvalue())
                self.assertNotIn("PRIVATE", log.getvalue() + str(result.exception))

    def test_draft_mutation_transport_only_targets_exact_draft_paths(self):
        client = bridge.DraftMutationClient("fixture-token", HTTPRedirectHandler)
        client._opener = MagicMock()
        response = client._opener.open.return_value.__enter__.return_value
        response.status = 200
        response.read.return_value = b'{"id":"draft_fixture","message":{"id":"new-message"}}'
        self.assertEqual("new-message", client.update("draft_fixture", b"raw fixture"))
        update = client._opener.open.call_args.args[0]
        self.assertEqual("PUT", update.get_method())
        self.assertEqual({"message": {"raw": "cmF3IGZpeHR1cmU="}}, json.loads(update.data))
        response.status = 204
        client.delete("draft_fixture")
        delete = client._opener.open.call_args.args[0]
        self.assertEqual("DELETE", delete.get_method())
        self.assertEqual("https://gmail.googleapis.com/gmail/v1/users/me/drafts/draft_fixture", update.full_url)
        self.assertEqual(update.full_url, delete.full_url)
        self.assertIsNone(delete.data)
        with self.assertRaisesRegex(bridge.BridgeError, "Invalid Gmail draft request"):
            client.update("send", b"fixture")
        self.assertEqual(2, client._opener.open.call_count)

    def test_json_duplicate_keys_invalid_utf8_and_nonfinite_are_rejected(self):
        for raw in (b'{"operation":"create","operation":"send"}', b'\xff', b'{"value":NaN}'):
            with self.subTest(raw=raw), self.assertRaises(bridge.BridgeError):
                bridge.decode_request(raw)

    def test_one_json_frame_and_no_second_request(self):
        left, right = socket.socketpair()
        self.addCleanup(left.close)
        self.addCleanup(right.close)
        left.sendall(b'{"version":1}\n')
        self.assertEqual({"version": 1}, bridge.read_request(right))
        left.sendall(b'{}\n{}\n')
        with self.assertRaises(bridge.BridgeError):
            bridge.read_request(right)

    def test_size_limit_and_total_read_deadline(self):
        left, right = socket.socketpair()
        self.addCleanup(left.close)
        self.addCleanup(right.close)
        with patch.object(bridge, "MAX_REQUEST", 16):
            left.sendall(b" " * 17)
            with self.assertRaises(bridge.BridgeError):
                bridge.read_request(right)
        with patch.object(bridge, "READ_TIMEOUT", 0.01):
            with self.assertRaises((bridge.BridgeError, TimeoutError)):
                bridge.read_request(right)

    def test_operation_deadline_interrupts_slow_existing_client(self):
        with self.assertRaises(bridge.OperationTimeout):
            with bridge.operation_deadline(0.01):
                signal.pause()

    def test_content_hash_contract_is_exact_utf8_with_nul_delimiters(self):
        fields = ("writer@example.invalid", "to@example.invalid", "Betreff ü", "Line1\nLine2 ä")
        self.assertEqual(hashlib.sha256(b"\0".join(x.encode() for x in fields)).hexdigest(), bridge.content_hash(*fields))

    def test_unix_socket_handler_accepts_same_uid_and_has_no_network_side_effect(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / ".local").mkdir()
            client = FakeClient()
            writer = bridge.Coordinator(root, "writer@example.invalid", root / "receipts",
                client_factory=lambda: client, helper_receipt_dir=root / "helper")
            path = root / "bridge.sock"
            server = bridge.Server(str(path), bridge.Handler)
            self.addCleanup(server.server_close)
            server.coordinator = writer
            result = []
            def call():
                with socket.socket(socket.AF_UNIX) as connection:
                    connection.settimeout(2)
                    connection.connect(str(path))
                    connection.sendall(json.dumps({"version": 1, "operation": "status", "account": "writer@example.invalid", "case_key": "a" * 64}).encode() + b"\n")
                    result.append(json.loads(connection.recv(bridge.MAX_RESPONSE)))
            thread = threading.Thread(target=call)
            thread.start()
            server.handle_request()
            thread.join(timeout=3)
            self.assertFalse(thread.is_alive())
            self.assertEqual("not_found", result[0]["error_code"])
            self.assertEqual((0, 0, 0), (client.auth_calls, client.create_calls, client.read_calls))

    def test_different_peer_uid_is_rejected_before_request_processing(self):
        class Connection:
            def getsockopt(self, *args):
                return bridge.struct.pack("3i", 123, os.getuid() + 1, 123)
            def settimeout(self, value):
                pass
            def sendall(self, value):
                self.response = json.loads(value)
        connection = Connection()
        handler = object.__new__(bridge.Handler)
        handler.request = connection
        handler.handle()
        self.assertEqual("invalid_request", connection.response["error_code"])
        self.assertFalse(connection.response["safe_to_retry"])


if __name__ == "__main__":
    unittest.main()
