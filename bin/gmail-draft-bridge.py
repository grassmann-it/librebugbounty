#!/usr/bin/env python3
"""Private local Gmail draft writer; credentials stay with the existing report-gen client.

One bounded JSON request and response per Unix socket connection. Only drafts
created by this bridge can be replaced or deleted. The protocol has no send operation.
"""
from __future__ import annotations

import argparse
import base64
from contextlib import contextmanager, suppress
from datetime import datetime, timezone
from email import policy
from email.errors import MessageError
from email.parser import BytesParser
from email.header import decode_header, make_header
from email.utils import getaddresses, parsedate_to_datetime
import fcntl
import hashlib
import importlib
import ipaddress
from itertools import chain, islice
import json
import math
import os
from pathlib import Path
import quopri
import re
import signal
import socket
import socketserver
import sqlite3
import stat
import struct
import sys
import tempfile
import time
import uuid
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode
from urllib.request import Request, build_opener


MAX_REQUEST = 160 * 1024
MAX_RESPONSE = 16 * 1024
MAX_READ_RESPONSE = 1024 * 1024
BRIDGE_VERSION = "1.7.0"
SYNC_PAGE = 12
SYNC_MAX_MESSAGES = 2000
SENT_SEARCH_LIMIT = 20
READ_TIMEOUT = 5
OPERATION_TIMEOUT = 90
MX_TIMEOUT = 2.0
HASH = re.compile(r"[a-f0-9]{64}\Z")
MAILBOX = re.compile(r"[A-Za-z0-9.!#$%&'*+/=?^_`{|}~-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+\Z")
GMAIL_ID = re.compile(r"[A-Za-z0-9_-]{1,128}\Z")
RFC_ID = re.compile(r"[a-zA-Z0-9][a-zA-Z0-9._+=-]{0,126}@[a-zA-Z0-9-]+(?:\.[a-zA-Z0-9-]+)+\Z")
HOST = re.compile(r"(?=.{1,253}\Z)[a-z0-9-]+(?:\.[a-z0-9-]+)+\Z")
DNS_LABEL = re.compile(r"[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\Z")
# Mail exchanger targets are DNS names and may carry underscore labels such as "_dc-mx".
MX_LABEL = re.compile(r"[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?\Z")
SOURCE_REF = re.compile(r"[a-zA-Z0-9_-]{1,128}\Z")
COMMON = {"version", "operation", "account", "case_key"}
CREATE = COMMON | {"attempt_id", "fingerprint", "content_sha256", "recipient", "subject", "body"}
RECONCILE = COMMON | {"attempt_id", "content_sha256"}
DELETION_READ = {"deletion_draft_id", "verify_draft"}
MISSING_READ = {"confirm_missing", "expected_message_id", "commit_missing", "operator"}
REPLACEMENT_READ = {"replacement_draft_id", "expected_message_id", "expected_content_sha256", "fingerprint", "recipient", "subject", "body"}
READ_DRAFT = RECONCILE | {"draft_id", "message_id"}
REPLACE = COMMON | {"draft_id", "recipient", "subject", "body"}
REPLACE_OPTIONS = {"expected_content_sha256", "expected_message_id", "fingerprint", "in_place_only", "text_edit"}
TEXT_EDIT_FIELDS = {"attempt_id", "message_id", "raw_sha256"}
TEXT_EDIT_SELECTORS = {"remove_exact", "replace_exact"}
TEXT_UPDATE_PHASES = {"text_updating", "text_updated"}
TEXT_EDIT_SENTENCES = {
    "Die Schwachstelle ist bestätigt.",
    "Die Cross-Site-Scripting-Lücken sind bestätigt.",
}
# Keep exact removal available for older English drafts without storing their wording.
LEGACY_ENGLISH_SENTENCE_HASHES = {
    "87e8df32a3402084ef9de2de9699710279ff9192924e220d57896fe5af208ff7",
    "fbee87c05e90ccd2fbef75adb789dc45445c699f4eab10b3b2b0d274715450a2",
}
DELETE = RECONCILE | {"draft_id"}
CONFIRMED_DELETE = {"version", "operation", "account", "draft_id", "expected_recipient"}
STATES = {"pending", "uncertain", "verification_failed", "verified", "rejected", "delete_readback_pending", "deleted_internal"}
VERIFIED = {"verified", "verified_marked"}
MESSAGES = {
    "invalid_request": "Invalid Gmail draft request.",
    "busy": "Another Gmail writer is active. No new draft was requested.",
    "account_mismatch": "The configured Gmail account could not be confirmed.",
    "authentication_failed": "The existing Gmail connection could not be used.",
    "case_locked": "This case already has a Gmail operation. Check its recorded result.",
    "known_receipt": "An existing Gmail receipt requires review. No new draft was requested.",
    "not_found": "No matching local Gmail operation was found.",
    "uncertain": "The Gmail result is unknown. Do not create another draft.",
    "verification_failed": "The existing draft could not be fully verified. No new draft was requested.",
    "draft_removed": "The known draft is absent. No matching sent message was verified.",
    "draft_sent": "The known message was verified in Sent.",
    "already_sent": "The draft or its thread has a sent message.",
    "draft_missing": "The recorded Gmail draft is missing.",
    "draft_present": "The recorded Gmail draft still exists.",
    "gmail_message_present": "The recorded Gmail message still exists.",
    "sent_check_unavailable": "Sent could not be checked for the recorded draft.",
    "ambiguous_sent": "Sent contains possible matches for the recorded draft.",
    "not_a_draft": "The Gmail object is not an unsent draft outside Trash.",
    "recipient_mismatch": "The draft recipient differs from the confirmed mailbox.",
    "not_lbb_draft": "No unsent disclosure writer attempt matches the draft ID.",
    "gmail_changed_by_user": "The Gmail draft differs from the verified content. Review it in Gmail.",
    "gmail_message_id_mismatch": "The Gmail message ID differs from the attempt.",
    "gmail_invalid_readback": "The new Gmail message ID differs from the create receipt.",
    "invalid_text_edit": "The requested change does not match the exact text edit.",
    "auto_mutations_disabled": "Automatic Gmail draft changes are disabled. This draft awaits an operator.",
    "draft_not_verified": "No matching verified draft is recorded for this case.",
    "not_verified": "No matching verified draft is recorded for this case.",
    "delete_readback_pending": "The draft deletion is awaiting readback.",
    "delete_tracking_unresolved": "Tracking could not determine whether the missing draft was sent.",
    "legacy_replacement_pending": "A legacy delete-and-create replacement requires manual review.",
    "replacement_pending": "An earlier replacement must be resolved before another change.",
    "replacement_in_flight": "The replacement journal is still open. Resume the replacement before reconciling.",
    "gmail_text_edit_replay": "The Gmail text edit is verified. Run gmail-text-edit again to record it in the case.",
    "replacement_read_unavailable": "The draft thread could not be checked for sent messages.",
    "update_unsupported": "Gmail does not support updating this draft in place. The original draft was kept.",
    "storage_failed": "The local Gmail operation could not be safely recorded.",
    "unavailable": "The local Gmail writer is unavailable.",
    "gmail_rate_limited": "Gmail temporarily limited requests. Try again later.",
    "gmail_auth_failed": "Gmail rejected the existing authorization.",
    "gmail_permission_denied": "The existing Gmail authorization lacks permission.",
    "recipient_mx_missing": "The recipient domain has no confirmed mail exchanger.",
}


class BridgeError(Exception):
    def __init__(self, code: str):
        super().__init__(MESSAGES.get(code, MESSAGES["unavailable"]))
        self.code = code
        if code == "unavailable":
            # Content-free diagnostics: only the raising function name and line number.
            with suppress(Exception):
                frame = sys._getframe(1)
                if frame.f_code.co_name == "unavailable" and frame.f_back is not None:
                    frame = frame.f_back
                print(f"unavailable site={frame.f_code.co_name}:{frame.f_lineno}", file=sys.stderr)


class VerificationError(BridgeError):
    def __init__(self, check: str):
        super().__init__("verification_failed")
        with suppress(OSError):
            print(f"verify_failed check={check}", file=sys.stderr)


def log_unavailable(site: str, error: BaseException | None = None) -> None:
    """One stderr line naming a fixed code site and an exception class; never content, addresses or IDs."""
    with suppress(OSError):
        print(f"unavailable site={site} exc={type(error).__name__ if error is not None else 'BridgeError'}",
              file=sys.stderr)


def unavailable(site: str) -> BridgeError:
    log_unavailable(site)
    return BridgeError("unavailable")


@contextmanager
def _log_unexpected(site: str):
    """Name the site of an exception that would otherwise surface only as a generic unavailable; re-raise it."""
    try:
        yield
    except BridgeError:
        raise
    except Exception as error:
        log_unavailable(site, error)
        raise


RATE_REASONS = {"rateLimitExceeded", "userRateLimitExceeded", "RESOURCE_EXHAUSTED", "quotaExceeded"}
AUTH_REASONS = {"invalid_grant", "invalid_client", "invalid_token", "unauthorized", "authError", "UNAUTHENTICATED"}
PERMISSION_REASONS = {"insufficientPermissions", "PERMISSION_DENIED", "forbidden", "domainPolicy",
                      "accessNotConfigured", "access_denied", "invalid_scope"}
GMAIL_REASONS = RATE_REASONS | AUTH_REASONS | PERMISSION_REASONS | {
    "badRequest", "notFound", "backendError", "dailyLimitExceeded", "failedPrecondition",
    "INVALID_ARGUMENT", "NOT_FOUND", "FAILED_PRECONDITION", "INTERNAL", "UNAVAILABLE", "DEADLINE_EXCEEDED",
}


def gmail_reason(error):
    try:
        raw = error.read(16385)
        body = json.loads(raw) if len(raw) <= 16384 else {}
        detail = body.get("error")
        if isinstance(detail, dict):
            entries = detail.get("errors")
            reasons = [entry.get("reason") for entry in entries if isinstance(entry, dict)] if isinstance(entries, list) else []
            candidates = (*reasons, detail.get("status"))
        else:
            candidates = (detail,)
        # Only known codes can leave the response body, even if Google returns arbitrary text.
        known = [code for code in candidates if isinstance(code, str) and code in GMAIL_REASONS]
        return next((code for code in known if code in RATE_REASONS), known[0] if known else None)
    except (AttributeError, OSError, ValueError):
        return None


def retry_delay(headers):
    value = headers.get("Retry-After") if headers is not None else None
    if not isinstance(value, str):
        return None
    try:
        if re.fullmatch(r"[0-9]{1,10}", value.strip()):
            delay = int(value)
        else:
            date = parsedate_to_datetime(value)
            if date.tzinfo is None:
                date = date.replace(tzinfo=timezone.utc)
            delay = math.ceil(date.timestamp() - time.time())
        return min(delay, 2147483647) if delay > 0 else None
    except (ValueError, TypeError, OverflowError, OSError):
        return None


class GmailHttpError(BridgeError):
    def __init__(self, error, *, oauth=False, code=None):
        self.status = error.code
        self.reason = gmail_reason(error)
        with suppress(OSError):
            error.close()
        self.retry_after = None
        if code is None:
            if self.status == 429 or (self.status == 403 and self.reason in RATE_REASONS):
                code = "gmail_rate_limited"
                self.retry_after = retry_delay(error.headers)
            elif self.status == 401 or self.reason in AUTH_REASONS:
                code = "gmail_auth_failed"
            elif self.status == 403 or self.reason in PERMISSION_REASONS:
                code = "gmail_permission_denied"
            else:
                code = f"gmail_http_{self.status}"
        super().__init__(code)
        print(f"Gmail {'OAuth' if oauth else 'API'} HTTP {self.status} "
              f"reason={self.reason or 'unknown'} error_code={code}", file=sys.stderr)

    @property
    def refused(self):
        # Explicit authorization, permission and rate refusals cannot have created a draft.
        return self.status < 500 and self.code in {"gmail_rate_limited", "gmail_auth_failed", "gmail_permission_denied"}


@contextmanager
def gmail_errors(*, oauth=False):
    try:
        yield
    except Exception as error:
        # Report-gen may wrap the HTTP error, including with a suppressed traceback.
        cause, seen = error, set()
        while cause is not None and cause not in seen:
            if isinstance(cause, HTTPError):
                raise GmailHttpError(cause, oauth=oauth) from None
            if isinstance(cause, BridgeError):
                break
            seen.add(cause)
            cause = cause.__cause__ or cause.__context__
        raise


class OperationTimeout(Exception):
    pass


def content_hash(account: str, recipient: str, subject: str, body: str) -> str:
    """Wire contract: exact UTF-8 fields joined with three NUL separators."""
    return hashlib.sha256("\0".join((account, recipient, subject, body)).encode("utf-8")).hexdigest()


def _text(value: object, limit: int, multiline: bool = False, allow_cr: bool = False) -> bool:
    if not isinstance(value, str) or not value:
        return False
    try:
        if len(value.encode("utf-8")) > limit:
            return False
    except UnicodeError:
        return False
    allowed = ("\n\t" if multiline else "") + ("\r" if allow_cr else "")
    return not any(ord(c) < 32 and c not in allowed or ord(c) == 127 for c in value)


def valid_attempt_id(value):
    try:
        return isinstance(value, str) and str(uuid.UUID(value)) == value
    except ValueError:
        return False


def valid_text_edit(data):
    if not valid_attempt_id(data.get("attempt_id")) or not valid_id(data.get("message_id")):
        return False
    if "replace_exact" in data:
        pairs = data["replace_exact"]
        return (isinstance(pairs, list) and bool(pairs)
                and all(isinstance(pair, list) and len(pair) == 2 and pair[0] != pair[1]
                        and _text(pair[0], 128 * 1024, multiline=True, allow_cr=True)
                        and (pair[1] == "" or _text(pair[1], 128 * 1024, multiline=True, allow_cr=True)) for pair in pairs)
                and len({old for old, _ in pairs}) == len(pairs))
    sentences = data.get("remove_exact")
    max_sentences = len(TEXT_EDIT_SENTENCES) + len(LEGACY_ENGLISH_SENTENCE_HASHES)
    return (isinstance(sentences, list) and 1 <= len(sentences) <= max_sentences
            and all(isinstance(sentence, str) and (sentence in TEXT_EDIT_SENTENCES
                    or hashlib.sha256(sentence.encode("utf-8", errors="surrogatepass")).hexdigest() in LEGACY_ENGLISH_SENTENCE_HASHES)
                    for sentence in sentences)
            and len(set(sentences)) == len(sentences))


def validate_request(data: object, account: str) -> dict:
    if not isinstance(data, dict) or data.get("version") != 1 or isinstance(data.get("version"), bool):
        raise BridgeError("invalid_request")
    operation = data.get("operation")
    if operation in ("delete_confirmed", "preview_confirmed_delete"):
        fields = CONFIRMED_DELETE | ({"confirm", "expected_message_id"} if operation == "delete_confirmed" else set())
        if (set(data) != fields or data["account"] != account or not valid_id(data["draft_id"])
                or not valid_search_mailbox(data["expected_recipient"])
                or (operation == "delete_confirmed"
                    and (data["confirm"] is not True or not valid_id(data["expected_message_id"])))):
            raise BridgeError("invalid_request")
        return data | {"expected_recipient": data["expected_recipient"].lower()}
    if operation == "sent_search":
        common = {"version", "operation", "account"}
        required = set(data) - {"since", "limit", "page_token"}
        since = data.get("since", 0)
        limit = data.get("limit", SENT_SEARCH_LIMIT)
        token = data.get("page_token", "")
        if (required not in (common | {"recipient"}, common | {"recipient_domain"})
                or data.get("account") != account or type(since) is not int or not 0 <= since <= 253402300799
                or type(limit) is not int or not 1 <= limit <= SENT_SEARCH_LIMIT
                or not isinstance(token, str) or len(token) > 2048 or ("page_token" in data and not token)):
            raise BridgeError("invalid_request")
        if "recipient" in data:
            if not valid_search_mailbox(data["recipient"]):
                raise BridgeError("invalid_request")
            return data | {"recipient": data["recipient"].lower()}
        domain = data["recipient_domain"]
        if not isinstance(domain, str) or not valid_search_domain(domain.lower()):
            raise BridgeError("invalid_request")
        return data | {"recipient_domain": domain.lower()}
    if operation == "sync":
        fields = {"version", "operation", "account", "offset", "scan_sent"}
        options = {"limit", "message_budget", "fresh_run"}
        if (set(data) - options != fields
                or data.get("account") != account or type(data.get("offset")) is not int
                or not 0 <= data["offset"] <= 1000000 or type(data.get("scan_sent")) is not bool
                or type(data.get("limit", SYNC_PAGE)) is not int or not 1 <= data.get("limit", SYNC_PAGE) <= SYNC_PAGE
                or type(data.get("message_budget", 200)) is not int
                or not 1 <= data.get("message_budget", 200) <= SYNC_MAX_MESSAGES
                or type(data.get("fresh_run", True)) is not bool):
            raise BridgeError("invalid_request")
        return data
    fields = {"create": CREATE, "reconcile": RECONCILE, "track": RECONCILE, "status": COMMON,
              "replace": REPLACE, "delete": DELETE, "read_draft": READ_DRAFT}
    optional = REPLACE_OPTIONS & data.keys() if operation == "replace" else set()
    if operation == "read_draft":
        optional = TEXT_EDIT_SELECTORS & data.keys()
    replacement_read = operation == "reconcile" and "replacement_draft_id" in data
    if replacement_read:
        optional = REPLACEMENT_READ
        if not optional <= data.keys() or not valid_id(data["replacement_draft_id"]):
            raise BridgeError("invalid_request")
    deletion_read = operation == "reconcile" and "deletion_draft_id" in data
    if deletion_read:
        optional = DELETION_READ
        if not optional <= data.keys() or not valid_id(data["deletion_draft_id"]) or type(data["verify_draft"]) is not bool:
            raise BridgeError("invalid_request")
        if "confirm_deleted" in data:
            if not data["verify_draft"] or data["confirm_deleted"] != data["deletion_draft_id"]:
                raise BridgeError("invalid_request")
            optional = optional | {"confirm_deleted"}
    if operation == "reconcile" and "confirm_missing" in data:
        optional = MISSING_READ
        if (not optional <= data.keys() or not valid_id(data["confirm_missing"])
                or not valid_id(data["expected_message_id"]) or type(data["commit_missing"]) is not bool
                or not _text(data["operator"], 128)):
            raise BridgeError("invalid_request")
    mutation = operation in ("replace", "delete")
    origin = {"origin"} & data.keys() if mutation else set()
    if (not isinstance(operation, str) or set(data) - optional - origin != fields.get(operation)
            or data.get("account") != account
            or (origin and data["origin"] not in ("manual", "auto"))):
        raise BridgeError("invalid_request")
    if not isinstance(data.get("case_key"), str) or not HASH.fullmatch(data["case_key"]):
        raise BridgeError("invalid_request")
    if operation in ("replace", "delete", "read_draft") and not valid_id(data["draft_id"]):
        raise BridgeError("invalid_request")
    if "expected_message_id" in optional and not valid_id(data["expected_message_id"]):
        raise BridgeError("invalid_request")
    if operation in ("create", "reconcile", "track", "delete", "read_draft"):
        if (not valid_attempt_id(data["attempt_id"]) or not isinstance(data["content_sha256"], str)
                or not HASH.fullmatch(data["content_sha256"])):
            raise BridgeError("invalid_request")
    if operation == "read_draft" and (len(optional) != 1 or not valid_text_edit(data)):
        raise BridgeError("invalid_request")
    exact_replacement = False
    if "text_edit" in optional:
        edit = data["text_edit"]
        if (not isinstance(edit, dict) or len(TEXT_EDIT_SELECTORS & edit.keys()) != 1
                or edit.keys() - TEXT_EDIT_SELECTORS != TEXT_EDIT_FIELDS or not valid_text_edit(edit)
                or not isinstance(edit["raw_sha256"], str) or not HASH.fullmatch(edit["raw_sha256"])
                or data.get("origin") != "manual"):
            raise BridgeError("invalid_request")
        exact_replacement = "replace_exact" in edit
        fences = {"in_place_only", "expected_message_id"} if exact_replacement else set()
        if (optional != {"text_edit", "expected_content_sha256"} | fences
                or (exact_replacement and data["expected_message_id"] != edit["message_id"])):
            raise BridgeError("invalid_request")
    if operation in ("create", "replace") or replacement_read:
        body = data["body"]
        valid_body = _text(body, 128 * 1024, multiline=True) and body.strip()
        if "text_edit" in optional and isinstance(body, str):
            valid_body = body == "" or _text(body, 128 * 1024, multiline=True, allow_cr=exact_replacement)
        if (not _text(data["recipient"], 254) or not MAILBOX.fullmatch(data["recipient"])
                or not _text(data["subject"], 1024) or not data["subject"].strip()
                or not valid_body):
            raise BridgeError("invalid_request")
        digest = content_hash(account, data["recipient"], data["subject"], data["body"])
        hashes = {"fingerprint", "expected_content_sha256"} if replacement_read else (
            (optional - {"in_place_only", "text_edit", "expected_message_id"}) | ({"fingerprint"} if operation == "create" else set()))
        if any(not isinstance(data[key], str) or not HASH.fullmatch(data[key]) for key in hashes):
            raise BridgeError("invalid_request")
        if "in_place_only" in optional and data["in_place_only"] is not True:
            raise BridgeError("invalid_request")
        if (operation == "create" or replacement_read) and digest != data["content_sha256"]:
            raise BridgeError("invalid_request")
        if operation == "replace":
            return {"fingerprint": digest, **data, "content_sha256": digest} | ({} if "text_edit" in data else {"in_place_only": True})
    return data


def private_directory(path: Path) -> None:
    if path.is_symlink():
        raise BridgeError("storage_failed")
    path.mkdir(mode=0o700, parents=True, exist_ok=True)
    info = path.stat()
    if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.getuid():
        raise BridgeError("storage_failed")
    path.chmod(0o700)


@contextmanager
def file_lock(path: Path):
    fd = os.open(path, os.O_CREAT | os.O_RDWR | getattr(os, "O_NOFOLLOW", 0), 0o600)
    try:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid():
            raise BridgeError("storage_failed")
        try:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise BridgeError("busy") from None
        yield
    finally:
        os.close(fd)


class Ledger:
    """One durable operation per account and case, including uncertain attempts."""
    def __init__(self, directory: Path):
        private_directory(directory)
        self.path = directory / "gmail-drafts.sqlite3"
        if self.path.is_symlink():
            raise BridgeError("storage_failed")
        fd = os.open(self.path, os.O_CREAT | os.O_RDWR | getattr(os, "O_NOFOLLOW", 0), 0o600)
        try:
            if os.fstat(fd).st_uid != os.getuid():
                raise BridgeError("storage_failed")
            os.fchmod(fd, 0o600)
        finally:
            os.close(fd)
        with self.connect() as db:
            db.execute("""CREATE TABLE IF NOT EXISTS gmail_attempt (
                account TEXT NOT NULL, case_key TEXT NOT NULL, attempt_id TEXT NOT NULL,
                fingerprint TEXT NOT NULL, content_sha256 TEXT NOT NULL,
                recipient TEXT NOT NULL, subject TEXT NOT NULL, body TEXT NOT NULL,
                state TEXT NOT NULL, draft_id TEXT, message_id TEXT, verified_message_id TEXT, draft_from TEXT, error_code TEXT,
                safe_to_retry INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL,
                PRIMARY KEY(account, attempt_id)
            )""")
            columns = {column["name"] for column in db.execute("PRAGMA table_info(gmail_attempt)")}
            for column in ("verified_message_id", "draft_from", "missing_evidence"):
                if column not in columns:
                    db.execute(f"ALTER TABLE gmail_attempt ADD COLUMN {column} TEXT")
            db.execute("""CREATE UNIQUE INDEX IF NOT EXISTS gmail_active_case_v3 ON gmail_attempt(account,case_key)
                WHERE state NOT IN ('rejected','deleted_internal','missing_external')""")
            db.execute("DROP INDEX IF EXISTS gmail_active_case_v2")
            db.execute("DROP INDEX IF EXISTS gmail_active_case")
            db.execute("""CREATE TABLE IF NOT EXISTS gmail_replacement (
                id INTEGER PRIMARY KEY, account TEXT NOT NULL, attempt_id TEXT NOT NULL,
                old_draft_id TEXT NOT NULL, old_content_sha256 TEXT NOT NULL, old_receipt TEXT NOT NULL,
                content_sha256 TEXT NOT NULL, fingerprint TEXT NOT NULL, phase TEXT NOT NULL,
                draft_id TEXT, message_id TEXT, replaced_at INTEGER
            )""")
            db.execute("""CREATE UNIQUE INDEX IF NOT EXISTS gmail_pending_replacement
                ON gmail_replacement(account,attempt_id) WHERE phase<>'done'""")
            db.execute("""CREATE INDEX IF NOT EXISTS gmail_replacement_history
                ON gmail_replacement(account,attempt_id,id DESC)""")
            db.execute("""CREATE TABLE IF NOT EXISTS gmail_confirmed_deletion (
                account TEXT NOT NULL, draft_id TEXT NOT NULL, message_id TEXT NOT NULL,
                recipient TEXT NOT NULL, backup_id TEXT NOT NULL, deleted_at INTEGER NOT NULL,
                phase TEXT NOT NULL DEFAULT 'deleted', sent_evidence TEXT,
                PRIMARY KEY(account,draft_id)
            )""")
            deletion_columns = {column["name"] for column in db.execute("PRAGMA table_info(gmail_confirmed_deletion)")}
            if "phase" not in deletion_columns:
                db.execute("ALTER TABLE gmail_confirmed_deletion ADD COLUMN phase TEXT NOT NULL DEFAULT 'deleted'")
            if "sent_evidence" not in deletion_columns:
                db.execute("ALTER TABLE gmail_confirmed_deletion ADD COLUMN sent_evidence TEXT")

    @contextmanager
    def connect(self):
        db = sqlite3.connect(self.path, timeout=2)
        try:
            db.row_factory = sqlite3.Row
            db.execute("PRAGMA synchronous=FULL")
            with db:
                yield db
        finally:
            db.close()

    def get(self, account: str, case_key: str, attempt_id: str | None = None, active: bool = False) -> dict | None:
        with self.connect() as db:
            sql, params = "SELECT * FROM gmail_attempt WHERE account=? AND case_key=?", [account, case_key]
            if attempt_id is not None:
                sql += " AND attempt_id=?"
                params.append(attempt_id)
            if active:
                sql += " AND state NOT IN ('deleted_internal','missing_external') AND (state<>'rejected' OR safe_to_retry=0)"
            sql += " ORDER BY (state NOT IN ('rejected','deleted_internal','missing_external')) DESC, rowid DESC LIMIT 1"
            row = db.execute(sql, params).fetchone()
        return dict(row) if row else None

    def reserve(self, request: dict, state: str = "pending", code: str | None = None, safe: bool = False,
                *, draft_from: str | None = None) -> dict:
        now = int(time.time())
        fields = ("account", "case_key", "attempt_id", "fingerprint", "content_sha256", "recipient", "subject", "body")
        with self.connect() as db:
            db.execute("INSERT INTO gmail_attempt (" + ",".join(fields) + ",draft_from,state,error_code,safe_to_retry,created_at,updated_at) VALUES (" + ",".join("?" for _ in range(14)) + ")",
                       tuple(request[k] for k in fields) + (draft_from, state, code, int(safe), now, now))
        return self.get(request["account"], request["case_key"], request["attempt_id"])

    def reject(self, request: dict, code: str, safe: bool) -> dict:
        try:
            return self.reserve(request, "rejected", code, safe)
        except sqlite3.IntegrityError:
            row = self.get(request["account"], request["case_key"], request["attempt_id"])
            if row and row["content_sha256"] == request["content_sha256"] and row["fingerprint"] == request["fingerprint"]:
                return row
            raise BridgeError("case_locked") from None

    def update(self, row: dict, state: str, *, draft_id: str | None = None,
               message_id: str | None = None, draft_from: str | None = None,
               error_code: str | None = None, safe_to_retry: bool = False) -> dict:
        if state not in STATES | VERIFIED:
            raise BridgeError("storage_failed")
        with self.connect() as db:
            changed = db.execute("""UPDATE gmail_attempt SET state=?, draft_id=COALESCE(?,draft_id),
                message_id=COALESCE(?,message_id), verified_message_id=COALESCE(?,verified_message_id),
                draft_from=COALESCE(?,draft_from), error_code=?, updated_at=?, safe_to_retry=?
                WHERE account=? AND case_key=? AND attempt_id=? AND content_sha256=?""",
                (state, draft_id, message_id, message_id if state in VERIFIED else None,
                 draft_from, error_code, int(time.time()), int(safe_to_retry),
                 row["account"], row["case_key"], row["attempt_id"], row["content_sha256"])).rowcount
            if changed != 1:
                raise BridgeError("storage_failed")
        return self.get(row["account"], row["case_key"], row["attempt_id"])

    def record_missing(self, row: dict, evidence: dict, confirm_local) -> None:
        binding = tuple(row[key] for key in ("account", "case_key", "attempt_id", "content_sha256", "draft_id", "message_id"))
        changes = evidence["checked_at"], json.dumps(evidence)
        where = """WHERE account=? AND case_key=? AND attempt_id=? AND content_sha256=?
            AND state IN ('verified_marked','verified') AND safe_to_retry=0 AND draft_id=? AND message_id=? AND missing_evidence IS NULL"""
        with self.connect() as db:
            # Reserve the ledger writer and check the binding before allowing the app to commit.
            db.execute("BEGIN IMMEDIATE")
            if db.execute("SELECT 1 FROM gmail_attempt " + where, binding).fetchone() is None:
                raise BridgeError("gmail_changed_by_user")
            confirm_local()
            changed = db.execute("""UPDATE gmail_attempt SET state='missing_external', safe_to_retry=1,
                error_code=NULL, updated_at=?, missing_evidence=? """ + where,
                (*changes, *binding)).rowcount
            if changed != 1:
                raise BridgeError("storage_failed")

    def confirmed_deletion(self, account, draft_id):
        with self.connect() as db:
            row = db.execute("SELECT * FROM gmail_confirmed_deletion WHERE account=? AND draft_id=?",
                             (account, draft_id)).fetchone()
        return dict(row) if row else None

    def has_draft_origin(self, account, draft_id):
        with self.connect() as db:
            return db.execute("""SELECT 1 FROM gmail_attempt WHERE account=?
                AND draft_id=? AND state NOT IN ('sent','missing_external') LIMIT 1""", (account, draft_id)).fetchone() is not None

    def draft_origin(self, account, draft_id):
        with self.connect() as db:
            rows = db.execute("""SELECT * FROM gmail_attempt WHERE account=? AND draft_id=?
                AND state NOT IN ('deleted_internal','sent','missing_external') LIMIT 2""", (account, draft_id)).fetchall()
        return dict(rows[0]) if len(rows) == 1 else None

    def begin_confirmed_deletion(self, account, draft_id, message_id, recipient, backup_id):
        with self.connect() as db:
            changed = db.execute("""INSERT INTO gmail_confirmed_deletion
                (account,draft_id,message_id,recipient,backup_id,deleted_at,phase) VALUES (?,?,?,?,?,0,'deleting')
                ON CONFLICT(account,draft_id) DO UPDATE SET message_id=excluded.message_id, backup_id=excluded.backup_id, phase='deleting'
                WHERE gmail_confirmed_deletion.phase IN ('deleting','dispatched')
                AND gmail_confirmed_deletion.recipient=excluded.recipient""",
                (account, draft_id, message_id, recipient, backup_id)).rowcount
            if changed != 1:
                raise BridgeError("storage_failed")

    def discard_confirmed_deletion(self, account, draft_id):
        with self.connect() as db:
            db.execute("DELETE FROM gmail_confirmed_deletion WHERE account=? AND draft_id=? AND phase IN ('deleting','dispatched')",
                       (account, draft_id))

    def dispatch_confirmed_deletion(self, account, draft_id):
        with self.connect() as db:
            changed = db.execute("""UPDATE gmail_confirmed_deletion SET phase='dispatched'
                WHERE account=? AND draft_id=? AND phase='deleting'""", (account, draft_id)).rowcount
            if changed != 1:
                raise BridgeError("storage_failed")

    def reset_rejected_deletion(self, account, draft_id):
        with self.connect() as db:
            db.execute("""UPDATE gmail_confirmed_deletion SET phase='deleting'
                WHERE account=? AND draft_id=? AND phase='dispatched'""", (account, draft_id))

    def finish_confirmed_deletion(self, account, draft_id, *, confirm_deleted=False):
        deleted_at = int(time.time())
        with self.connect() as db:
            changed = db.execute("""UPDATE gmail_confirmed_deletion SET phase='deleted', deleted_at=?
                WHERE account=? AND draft_id=? AND (phase='dispatched' OR (phase='deleting' AND ?))""",
                (deleted_at, account, draft_id, confirm_deleted)).rowcount
            if changed != 1:
                raise BridgeError("storage_failed")
            # Keep the existing message ID and digest so an app still bound to that version can adopt the deletion.
            db.execute("""UPDATE gmail_attempt SET state='deleted_internal', error_code=NULL, updated_at=?, safe_to_retry=0
                WHERE account=? AND draft_id=? AND state NOT IN ('deleted_internal','sent')""", (deleted_at, account, draft_id))
        return self.confirmed_deletion(account, draft_id)

    def mark_confirmed_deletion_sent(self, account, draft_id, evidence):
        with self.connect() as db:
            changed = db.execute("""UPDATE gmail_confirmed_deletion SET phase='sent', sent_evidence=?
                WHERE account=? AND draft_id=? AND phase IN ('deleting','dispatched')""",
                (json.dumps(evidence), account, draft_id)).rowcount
            if changed != 1:
                raise BridgeError("storage_failed")

    def observe_verified_draft(self, row, message_id, draft_from):
        if (message_id, message_id, draft_from) == (row["message_id"], row["verified_message_id"], row["draft_from"]):
            return
        with self.connect() as db:
            db.execute("""UPDATE gmail_attempt SET message_id=?, verified_message_id=?, draft_from=?
                WHERE account=? AND attempt_id=? AND draft_id=? AND message_id=? AND state=? AND content_sha256=?
                AND verified_message_id IS ? AND draft_from IS ?""",
                (message_id, message_id, draft_from, row["account"], row["attempt_id"], row["draft_id"],
                 row["message_id"], row["state"], row["content_sha256"], row["verified_message_id"], row["draft_from"]))

    def sync_receipts(self, account):
        with self.connect() as db:
            rows = db.execute("""SELECT a.case_key,a.attempt_id,a.state,a.draft_id,a.message_id,a.recipient,a.created_at,
                r.phase,r.message_id AS replacement_message_id
                FROM gmail_attempt a LEFT JOIN gmail_replacement r ON r.id=(
                    SELECT MAX(id) FROM gmail_replacement WHERE account=a.account AND attempt_id=a.attempt_id
                    AND (phase<>'done' OR draft_id IS NOT NULL)
                ) WHERE a.account=? AND a.draft_id IS NOT NULL AND a.state IN ('verified','verified_marked')
                ORDER BY a.rowid""", (account,)).fetchall()
        for row in rows:
            receipt = {"id": receipt_id("lbb", row["attempt_id"]), "attempt_id": row["attempt_id"],
                   "case_key": row["case_key"], "draft_id": row["draft_id"], "message_id": row["message_id"],
                   "recipient_domain": recipient_domain(row["recipient"]), "_recipient": row["recipient"],
                   "created_at": row["created_at"], "status": "draft",
                   "_replacing": row["phase"] not in (None, "done"),
                   "marker": tracking_marker({"account": account, "attempt_id": row["attempt_id"]})
                   if row["state"] == "verified_marked" else None}
            if row["phase"] == "done" and row["replacement_message_id"]:
                receipt["replacement_message_id"] = row["replacement_message_id"]
            yield receipt

    def replacement(self, row, pending_only=False):
        with self.connect() as db:
            # A closed attempt without a draft ID never replaced the active draft.
            match = db.execute("""SELECT * FROM gmail_replacement WHERE account=? AND attempt_id=?
                AND (phase<>'done' OR (NOT ? AND draft_id IS NOT NULL)) ORDER BY id DESC LIMIT 1""",
                (row["account"], row["attempt_id"], pending_only)).fetchone()
        return dict(match) if match else None

    def replacement_source_is_clear(self, request):
        with self.connect() as db:
            return db.execute("""SELECT 1 FROM gmail_attempt a
                WHERE a.account=? AND a.case_key=? AND a.draft_id=? AND a.content_sha256=?
                    AND a.message_id=? AND a.state IN ('verified','verified_marked')
                    AND NOT EXISTS (SELECT 1 FROM gmail_replacement r
                        WHERE r.account=a.account AND r.attempt_id=a.attempt_id AND r.phase<>'done')""",
                (request["account"], request["case_key"], request["draft_id"], request.get("expected_content_sha256"),
                 request.get("expected_message_id"))).fetchone() is not None

    def begin_replacement(self, row, request, message_id, phase="updating", text_edit=None):
        old_receipt = row if text_edit is None else row | {"text_edit": text_edit}
        with self.connect() as db:
            db.execute("""INSERT INTO gmail_replacement
                (account,attempt_id,old_draft_id,old_content_sha256,old_receipt,content_sha256,fingerprint,phase,message_id)
                VALUES (?,?,?,?,?,?,?,?,?)""",
                (row["account"], row["attempt_id"], row["draft_id"], row["content_sha256"], json.dumps(old_receipt),
                 request["content_sha256"], request["fingerprint"], phase, message_id))
        return self.replacement(row, pending_only=True)

    def replacement_phase(self, entry, phase, draft_id=None, message_id=None, *, old_receipt=None):
        with self.connect() as db:
            db.execute("""UPDATE gmail_replacement SET phase=?,draft_id=?,message_id=?,old_receipt=COALESCE(?,old_receipt)
                WHERE id=?""", (phase, draft_id, message_id, old_receipt, entry["id"]))
        entry.update(phase=phase, draft_id=draft_id, message_id=message_id)
        if old_receipt is not None:
            entry["old_receipt"] = old_receipt

    def keep_additional_text_draft(self, entry, reason):
        old = json.loads(entry["old_receipt"])
        old["text_edit"]["additional_draft"] = {"draft_id": entry["draft_id"],
            "message_id": entry["message_id"], "reason": reason}
        with self.connect() as db:
            # A closed entry without a replacement ID leaves the attempt and sync receipt on the original.
            db.execute("UPDATE gmail_replacement SET phase='done',draft_id=NULL,message_id=NULL,old_receipt=? WHERE id=?",
                       (json.dumps(old), entry["id"]))

    def text_edit_draft_ids(self, row):
        """Draft IDs that earlier journal entries of this attempt created or kept."""
        ids = set()
        with self.connect() as db:
            entries = db.execute("SELECT draft_id,old_receipt FROM gmail_replacement WHERE account=? AND attempt_id=?",
                                 (row["account"], row["attempt_id"])).fetchall()
        for entry in entries:
            ids.add(entry["draft_id"])
            try:
                ids.add(json.loads(entry["old_receipt"]).get("text_edit", {}).get("additional_draft", {}).get("draft_id"))
            except (ValueError, AttributeError):
                raise BridgeError("storage_failed") from None
        return ids - {None}

    def restore_text_edit_original(self, row, entry, old, reason):
        # The original draft stays the verified receipt. The closed entry has no replacement ID.
        receipt = json.loads(entry["old_receipt"])
        receipt["text_edit"]["additional_draft"] = {"draft_id": entry["draft_id"],
            "message_id": entry["message_id"], "reason": reason}
        with self.connect() as db:
            changed = db.execute("""UPDATE gmail_attempt SET state=?,error_code=NULL,safe_to_retry=0,updated_at=?
                WHERE account=? AND attempt_id=? AND content_sha256=? AND draft_id=? AND message_id=? AND state='uncertain'""",
                (old["state"], int(time.time()), row["account"], row["attempt_id"], row["content_sha256"],
                 row["draft_id"], row["message_id"])).rowcount
            closed = db.execute("""UPDATE gmail_replacement SET phase='done',draft_id=NULL,message_id=NULL,old_receipt=?
                WHERE id=? AND phase=?""", (json.dumps(receipt), entry["id"], entry["phase"])).rowcount
            if (changed, closed) != (1, 1):
                raise BridgeError("storage_failed")

    def finish_replacement(self, row, entry, target, message_id, marked, draft_from):
        now = int(time.time())
        fields = ("recipient", "subject", "body", "fingerprint", "content_sha256", "draft_id")
        with self.connect() as db:
            changed = db.execute("""UPDATE gmail_attempt SET recipient=?,subject=?,body=?,fingerprint=?,
                content_sha256=?,draft_id=?,message_id=?,verified_message_id=?,draft_from=?,state=?,error_code=NULL,updated_at=?
                WHERE account=? AND attempt_id=? AND content_sha256=?""",
                tuple(target[k] for k in fields) + (message_id, message_id, draft_from, "verified_marked" if marked else "verified", now,
                    row["account"], row["attempt_id"], row["content_sha256"])).rowcount
            if changed != 1:
                raise BridgeError("storage_failed")
            db.execute("UPDATE gmail_replacement SET phase='done',draft_id=?,message_id=?,replaced_at=? WHERE id=?",
                       (target["draft_id"], message_id, now, entry["id"]))
        return self.get(row["account"], row["case_key"], row["attempt_id"])


class ReportGenClient:
    """Only the existing report-gen authentication code touches OAuth files."""
    def __init__(self, root: Path):
        self.root = root.resolve()
        self.gmail = None
        self.writer = None
        self.tracking = None
        self.draft_mutation = None

    def authenticate(self, account: str, *, force_refresh=False) -> None:
        source = self.root / "src"
        if str(source) not in sys.path:
            sys.path.insert(0, str(source))
        gmail = importlib.import_module("report_gen.gmail")
        sync = importlib.import_module("report_gen.gmail_sync")
        if not Path(gmail.__file__).resolve().is_relative_to(source / "report_gen"):
            raise BridgeError("authentication_failed")
        token_path = self.root / ".local/secrets/gmail-token.json"
        # No duplicate OAuth loader, token store, login flow, or token output.
        data = gmail.token_data(token_path)
        if force_refresh:
            # The existing helper refreshes credentials without a cached access token.
            data = data | {"token": None}
        with gmail_errors(oauth=True):
            token = gmail.access_token(token_path, data)
        with gmail_errors():
            profile = sync.SentReadClient(token).profile()
        if profile.lower() != account:
            raise BridgeError("account_mismatch")
        self.gmail = gmail
        self.writer = gmail.DraftOnlyClient(token)
        self.tracking = DraftTrackingReader(token, gmail.NoRedirect)
        self.draft_mutation = DraftMutationClient(token, gmail.NoRedirect)

    def encode(self, recipient: str, subject: str, body: str) -> bytes:
        return self.gmail.encode_message(recipient, subject, body)

    def create(self, raw: bytes) -> dict:
        with gmail_errors():
            return self.writer.create_draft(base64.urlsafe_b64encode(raw).decode("ascii"))

    def read(self, draft_id: str) -> dict | None:
        return self.tracking.draft(draft_id, raw=True)

    def read_message(self, message_id: str) -> dict | None:
        return self.tracking.raw_message(message_id)

    def find_drafts(self, rfc822_message_id: str) -> dict:
        return self.tracking.draft_ids("rfc822msgid:" + rfc822_message_id)

    def update(self, draft_id: str, raw: bytes) -> str:
        return self.draft_mutation.update(draft_id, raw)

    def delete(self, draft_id: str) -> None:
        self.draft_mutation.delete(draft_id)


class DraftMutationClient:
    def __init__(self, token, no_redirect):
        self._token = token
        self._opener = build_opener(no_redirect())

    def update(self, draft_id, raw):
        body = json.dumps({"message": {"raw": base64.urlsafe_b64encode(raw).decode("ascii")}}).encode("ascii")
        result = self._request("PUT", draft_id, body)
        try:
            message_id = result["message"]["id"]
            if result["id"] == draft_id and valid_id(message_id):
                return message_id
        except (KeyError, TypeError):
            pass
        raise BridgeError("uncertain")

    def delete(self, draft_id):
        self._request("DELETE", draft_id)

    def _request(self, method, draft_id, body=None):
        if not valid_id(draft_id):
            raise BridgeError("invalid_request")
        request = Request("https://gmail.googleapis.com/gmail/v1/users/me/drafts/" + draft_id, body,
                          {"Authorization": "Bearer " + self._token, "Content-Type": "application/json"}, method=method)
        try:
            with self._opener.open(request, timeout=15) as response:
                if response.status not in ((200,) if method == "PUT" else (200, 204)):
                    raise BridgeError("uncertain")
                if method == "PUT":
                    limit = 256 * 1024
                    data = response.read(limit + 1)
                    if len(data) > limit:
                        raise BridgeError("uncertain")
                    try:
                        return json.loads(data)
                    except (ValueError, UnicodeError):
                        raise BridgeError("uncertain") from None
        except HTTPError as error:
            if method == "PUT" and error.code in (405, 501):
                raise GmailHttpError(error, code="update_unsupported") from None
            if error.code == 404:
                raise GmailHttpError(error, code="draft_missing") from None
            raise GmailHttpError(error) from None


class DraftTrackingReader:
    """Read known drafts and track Sent messages."""
    def __init__(self, token, no_redirect):
        self._token = token
        self._opener = build_opener(no_redirect())

    def _get(self, path, params):
        url = "https://gmail.googleapis.com/gmail/v1/users/me/" + path + "?" + urlencode(params, doseq=True)
        request = Request(url, headers={"Authorization": "Bearer " + self._token}, method="GET")
        try:
            with self._opener.open(request, timeout=15) as response:
                raw = response.read(256 * 1024 + 1)
                if response.status == 204 and path == "messages":
                    # Gmail answers a list search without matches and a narrowed `fields` set with 204 No Content.
                    return {}
                if response.status != 200:
                    with suppress(OSError):
                        print(f"read_status={response.status} kind={path.split('/')[0]} params={','.join(sorted(params))}", file=sys.stderr)
                    raise BridgeError("unavailable")
                if len(raw) > 256 * 1024:
                    # Even the largest bridge-generated raw draft fits in this limit.
                    with suppress(OSError):
                        print(f"oversize_read kind={path.split('/')[0]} format={params.get('format', '-')}", file=sys.stderr)
                    code = "gmail_changed_by_user" if path.startswith("drafts/") and params.get("format") == "raw" else "unavailable"
                    raise BridgeError(code)
        except HTTPError as error:
            if error.code == 404 and "/" in path:
                error.close()
                return None
            raise GmailHttpError(error) from None
        data = json.loads(raw)
        if not isinstance(data, dict):
            raise BridgeError("unavailable")
        return data

    def draft(self, ident, *, raw=False):
        if not valid_id(ident):
            raise BridgeError("unavailable")
        if raw:
            return self._get("drafts/" + ident, {"format": "raw", "fields": "id,message(id,threadId,labelIds,raw)"})
        return self._get("drafts/" + ident, {"format": "minimal", "fields": "id,message(id,labelIds)"})

    def raw_message(self, ident):
        if not valid_id(ident):
            raise BridgeError("unavailable")
        return self._get("messages/" + ident, {"format": "raw", "fields": "id,labelIds,raw"})

    def message(self, ident):
        if not valid_id(ident):
            raise BridgeError("unavailable")
        return self._get("messages/" + ident, {"format": "metadata",
            "metadataHeaders": ["Message-ID", "From", "To", "Cc", "Bcc", "Subject"],
            "fields": "id,threadId,internalDate,labelIds,payload(headers)"})

    def sent_headers(self, ident):
        if not valid_id(ident):
            raise BridgeError("unavailable")
        return self._get("messages/" + ident, {"format": "metadata",
            "metadataHeaders": ["Message-ID", "To", "Cc", "Bcc"],
            "fields": "id,internalDate,labelIds,payload(headers)"})

    def matching_ids(self, marker, before_page=None):
        return self._sent_ids("rfc822msgid:" + marker, before_page)

    def draft_ids(self, query):
        """Return {draft ID: message ID} for every draft that matches an exact query."""
        params = {"q": query, "maxResults": 50, "fields": "drafts(id,message(id)),nextPageToken"}
        seen, found = set(), {}
        for _ in range(10):
            page = self._get("drafts", params)
            entries = page.get("drafts", [])
            if not isinstance(entries, list):
                raise BridgeError("unavailable")
            for entry in entries:
                message = entry.get("message") if isinstance(entry, dict) else None
                ident = entry.get("id") if isinstance(entry, dict) else None
                message_id = message.get("id") if isinstance(message, dict) else None
                if not valid_id(ident) or not valid_id(message_id):
                    raise BridgeError("unavailable")
                found[ident] = message_id
            token = page.get("nextPageToken")
            if token is None:
                return found
            if not isinstance(token, str) or not token or len(token) > 2048 or token in seen:
                raise BridgeError("unavailable")
            seen.add(token)
            params["pageToken"] = token
        raise BridgeError("unavailable")

    def recipient_sent_ids(self, recipient, created_at):
        return self._sent_ids(f'in:sent to:{recipient} after:{created_at}', include_trash=True)

    def subject_sent_ids(self, subject, created_at):
        quoted = subject.replace("\\", "\\\\").replace('"', '\\"')
        return self._sent_ids(f'in:sent subject:"{quoted}" after:{created_at}', include_trash=True)

    def recipient_subject_ids(self, recipient, subject, created_at):
        quoted = subject.replace("\\", "\\\\").replace('"', '\\"')
        return self._sent_ids(f'in:sent to:{recipient} subject:"{quoted}" after:{created_at}')

    def sent_search_page(self, query, limit, token=None):
        params = {"q": query, "labelIds": "SENT", "maxResults": limit, "fields": "messages(id),nextPageToken"}
        if token is not None:
            params["pageToken"] = token
        return self._get("messages", params)

    def _sent_ids(self, query, before_page=None, include_trash=False):
        params = {"q": query, "labelIds": "SENT", "maxResults": 50,
                  "fields": "messages(id),nextPageToken"}
        if include_trash:
            # A sent copy moved to Trash or Spam must still block legacy confirmations.
            params["includeSpamTrash"] = "true"
        seen, ids = set(), set()
        for _ in range(10):
            if before_page is not None:
                before_page()
            page = self._get("messages", params)
            entries = page.get("messages", [])
            if not isinstance(entries, list):
                raise unavailable("sent_ids.entries")
            for entry in entries:
                ident = entry.get("id")
                if not valid_id(ident):
                    raise unavailable("sent_ids.entry_id")
                ids.add(ident)
            token = page.get("nextPageToken")
            if token is None:
                return ids
            if not isinstance(token, str) or not token or len(token) > 2048 or token in seen:
                raise unavailable("sent_ids.page_token")
            seen.add(token)
            params["pageToken"] = token
        raise unavailable("sent_ids.page_limit")

    def thread(self, ident):
        if not valid_id(ident):
            raise BridgeError("unavailable")
        return self._get("threads/" + ident, {"format": "metadata", "metadataHeaders": ["From", "Auto-Submitted"],
            "fields": "id,messages(id,threadId,internalDate,labelIds,payload(headers))"})


def valid_id(value):
    return isinstance(value, str) and GMAIL_ID.fullmatch(value) and value not in {
        "send", "import", "insert", "batchModify", "batchDelete", "modify", "trash", "untrash",
    }


def tracking_marker(row):
    digest = hashlib.sha256((row["account"] + "\0" + row["attempt_id"]).encode("utf-8")).hexdigest()
    return digest + "@drafts.invalid"


def receipt_id(source, key):
    return hashlib.sha256((source + "\0" + key).encode("utf-8")).hexdigest()


def receipt_object(path):
    if path.is_symlink() or not path.is_file():
        return {}
    with path.open("rb") as stream:
        raw = stream.read(64 * 1024 + 1)
    if len(raw) > 64 * 1024:
        return {}
    try:
        result = json.loads(raw)
        return result if isinstance(result, dict) else {}
    except (ValueError, UnicodeError):
        return {}


def host(value):
    try:
        value = value.rstrip(".").encode("idna").decode("ascii").lower()
        return value if HOST.fullmatch(value) else None
    except (AttributeError, UnicodeError):
        return None


def recipient_domain(value):
    return host(value.rsplit("@", 1)[1]) if isinstance(value, str) and MAILBOX.fullmatch(value) else None


def valid_search_domain(value):
    return bool(HOST.fullmatch(value) and all(DNS_LABEL.fullmatch(label) for label in value.split(".")))


def valid_search_mailbox(value):
    return (_text(value, 254) and MAILBOX.fullmatch(value)
            and valid_search_domain(value.rsplit("@", 1)[1].lower()))


def confirmed_draft_message(stored, draft_id):
    if stored is None:
        raise BridgeError("draft_missing")
    message = stored.get("message")
    labels = message.get("labelIds") if isinstance(message, dict) else None
    if (stored.get("id") != draft_id or not isinstance(labels, list) or "DRAFT" not in labels
            or "SENT" in labels or "TRASH" in labels or not valid_id(message.get("id"))):
        raise BridgeError("not_a_draft")
    return message


def dns_name(packet, offset):
    labels = []
    end = None
    length = 1
    while offset < len(packet):
        size = packet[offset]
        if size == 0:
            return b".".join(labels).lower(), end if end is not None else offset + 1
        if size & 0xC0 == 0xC0 and offset + 1 < len(packet):
            pointer = ((size & 0x3F) << 8) | packet[offset + 1]
            if pointer >= offset:
                break
            if end is None:
                end = offset + 2
            offset = pointer
            continue
        length += 1 + size
        if size > 63 or length > 255 or offset + 1 + size > len(packet):
            break
        label = packet[offset + 1:offset + 1 + size]
        if b"." in label:
            break
        labels.append(label)
        offset += 1 + size
    raise ValueError("Invalid DNS name")


def dns_mx_answers(packet, ident, domain):
    reply_id, flags, questions, answers, _, _ = struct.unpack_from("!6H", packet)
    rcode = flags & 0xF
    if reply_id != ident or flags & 0xFA00 != 0x8000 or questions != 1 or rcode not in (0, 3):
        raise ValueError("Invalid DNS reply")
    name, offset = dns_name(packet, 12)
    if name != domain or struct.unpack_from("!HH", packet, offset) != (15, 1):
        raise ValueError("Invalid DNS question")
    if rcode == 3:
        return ()
    offset += 4
    exchanges, aliases = {}, {}
    for _ in range(answers):
        name, offset = dns_name(packet, offset)
        kind, record_class, _, size = struct.unpack_from("!HHIH", packet, offset)
        start = offset + 10
        offset = start + size
        if offset > len(packet):
            raise ValueError("Truncated DNS record")
        if record_class != 1 or kind not in (5, 15):
            continue
        value, end = dns_name(packet, start + (2 if kind == 15 else 0))
        if end != offset:
            raise ValueError("Invalid DNS record size")
        if kind == 15:
            exchanges.setdefault(name, []).append(value.decode("ascii") if value else ".")
        else:
            aliases[name] = value
    seen = set()
    while domain in aliases:
        if domain in seen or domain in exchanges:
            raise ValueError("Invalid DNS alias")
        seen.add(domain)
        domain = aliases[domain]
    return exchanges.get(domain, ())


def udp_mx_lookup(domain, resolv_conf=Path("/etc/resolv.conf")):
    servers = []
    for line in resolv_conf.read_text().splitlines():
        fields = line.split("#", 1)[0].split()
        if len(fields) >= 2 and fields[0] == "nameserver":
            with suppress(ValueError):
                server = ipaddress.ip_address(fields[1])
                if server not in servers:
                    servers.append(server)
        if len(servers) == 3:
            break
    labels = domain.encode("ascii").split(b".")
    if any(not 1 <= len(label) <= 63 for label in labels):
        raise ValueError("Invalid DNS question")
    wire_name = b"".join(bytes([len(label)]) + label for label in labels) + b"\0"
    ident = int.from_bytes(os.urandom(2), "big")
    query = struct.pack("!6H", ident, 0x0100, 1, 0, 0, 0) + wire_name + struct.pack("!HH", 15, 1)
    deadline = time.monotonic() + MX_TIMEOUT
    for index, server in enumerate(servers):
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            break
        family = socket.AF_INET if server.version == 4 else socket.AF_INET6
        try:
            with socket.socket(family, socket.SOCK_DGRAM) as connection:
                connection.settimeout(remaining / (len(servers) - index))
                connection.connect((str(server), 53))
                connection.send(query)
                reply = connection.recv(4096)
            return dns_mx_answers(reply, ident, domain.encode("ascii"))
        except (OSError, ValueError, struct.error):
            continue
    raise OSError("DNS lookup failed")


def mx_lookup(domain):
    # The bridge is launched with the report-gen virtual environment's Python.
    try:
        import dns.resolver
    except ImportError:
        return udp_mx_lookup(domain)
    try:
        answer = dns.resolver.resolve(domain + ".", "MX", search=False, lifetime=MX_TIMEOUT)
    except (dns.resolver.NXDOMAIN, dns.resolver.NoAnswer):
        return ()
    except dns.exception.DNSException as error:
        raise OSError("DNS lookup failed") from error
    return [record.exchange.to_text() for record in answer]


def receipt_date(value):
    if type(value) is int and value > 0:
        return value
    try:
        instant = datetime.fromisoformat(value)
        return int(instant.timestamp()) if instant.tzinfo else None
    except (TypeError, ValueError, OverflowError, OSError):
        return None


def rfc_id(value):
    value = value.strip("<>") if isinstance(value, str) else ""
    return value if len(value) <= 255 and RFC_ID.fullmatch(value) else None


def legacy_receipt(path, source, account, case=None, scope=None):
    row = receipt_object(path)
    address = row.get("account")
    if address is not None and (not isinstance(address, str) or address.lower() != account):
        return None
    scope = scope or {}
    state = row.get("state")
    draft, message = (row.get(key) if valid_id(row.get(key)) else None for key in ("draft_id", "message_id"))
    address_to = row.get("to", row.get("recipient"))
    mail_domain = recipient_domain(address_to)
    recipient = mail_domain or host(row.get("recipient_domain"))
    marker = rfc_id(row.get("rfc822_message_id", row.get("marker")))
    sent = receipt_date(row.get("sent_at"))
    version = re.match(r"gmail(?:-sent)?\.v([0-9]{1,7})\.", path.name)
    revision = int(version[1]) if version else row.get("version")
    if version and "version" in row and row["version"] != revision:
        return None
    if state in ("sent", "applied", "verified") and row.get("match") == "recipient_after_draft" and address and sent and message and recipient:
        status = "sent"
    elif state in ("created", "verified", "verified_marked", "superseded", "cancelled_by_user") and (draft or message or marker):
        status, sent = "draft", None
    else:
        return None
    finding = scope.get("finding_id") or row.get("finding_id")
    instance = scope.get("source_instance_id")
    case = case or row.get("case_id")
    return {"id": receipt_id(source, (case if isinstance(case, str) else "") + "/" + path.name), "status": status, "draft_id": draft,
            "message_id": message, "marker": marker, "recipient_domain": recipient, "sent_at": sent,
            "_recipient": address_to if mail_domain else None,
            "created_at": receipt_date(row.get("created_at", row.get("at"))),
            "hostname": host(scope.get("host")) or host(scope.get("domain"))
            or host(row.get("hostname", row.get("host", row.get("domain")))),
            "finding_id": finding if isinstance(finding, str) and SOURCE_REF.fullmatch(finding) else None,
            "source_instance_id": instance if isinstance(instance, str) and SOURCE_REF.fullmatch(instance) else None,
            "legacy_case": case if isinstance(case, str) and SOURCE_REF.fullmatch(case) else None,
            "legacy_version": revision if type(revision) is int and 0 < revision <= 1000000 else None}


class SyncBudgetExhausted(Exception):
    pass


class SyncBudget:
    def __init__(self, limit):
        self.limit = limit
        self.used = 0

    def take(self):
        if self.used >= self.limit:
            raise SyncBudgetExhausted()
        self.used += 1


def scoped_sent(reader, row, budget):
    """Every Gmail message GET is justified by a local ID or exact RFC Message-ID search."""
    expected = row.get("recipient_domain")
    expected_mailbox = row.get("_recipient")
    marker = row.get("marker")
    known = row.get("message_id")
    draft = None
    if valid_id(row.get("draft_id")):
        budget.take()
        draft = reader.draft(row["draft_id"])
    if draft is not None:
        if draft.get("id") != row["draft_id"]:
            raise BridgeError("unavailable")
        current = draft.get("message", {})
        labels = current.get("labelIds", [])
        if "DRAFT" in labels and "TRASH" not in labels:
            return {"draft_seen": True}
        if not valid_id(known):
            known = current.get("id")

    def inspect(ident, exact_marker):
        budget.take()
        value = reader.sent_headers(ident)
        if value is None:
            return None, False
        if value.get("id") != ident or not isinstance(value.get("labelIds"), list):
            raise BridgeError("unavailable")
        if "SENT" not in value["labelIds"]:
            return None, "TRASH" in value["labelIds"]
        headers = value.get("payload", {}).get("headers", [])
        ids = [header["value"] for header in headers if header["name"].lower() == "message-id"]
        if exact_marker and ids != ["<" + marker + ">"]:
            return None, False
        mailboxes = {address.lower() for _, address in getaddresses(
            [header["value"] for header in headers if header["name"].lower() in ("to", "cc", "bcc")])}
        if expected_mailbox and expected_mailbox.lower() not in mailboxes:
            return None, False
        recipients = {recipient_domain(address) for address in mailboxes}
        recipients.discard(None)
        sent = int(value["internalDate"]) // 1000
        if not 0 < sent <= int(time.time()) + 60 or sent < (row.get("created_at") or 0):
            return None, False
        domain = expected if expected in recipients else next(iter(recipients)) if not expected and len(recipients) == 1 else None
        if not domain:
            return None, False
        return {"status": "sent", "message_id": ident, "sent_at": sent, "recipient_domain": domain}, False

    result, trashed = inspect(known, False) if valid_id(known) else (None, False)
    if result:
        return result
    if rfc_id(marker):
        matches = [result for ident in sorted(reader.matching_ids(marker, budget.take) - {known})
                   if (result := inspect(ident, True)[0])]
        if matches:
            return min(matches, key=lambda value: (value["sent_at"], value["message_id"]))
    return {"status": "deleted"} if trashed else {}


def sent_evidence(message, ident, row, marker_required):
    if not isinstance(message, dict) or message.get("id") != ident or not isinstance(message.get("labelIds"), list):
        raise BridgeError("unavailable")
    if "SENT" not in message["labelIds"]:
        return None
    headers = {}
    for header in message.get("payload", {}).get("headers", []):
        headers.setdefault(header["name"].lower(), []).append(header["value"])
    if marker_required and headers.get("message-id") != ["<" + tracking_marker(row) + ">"]:
        raise BridgeError("unavailable")
    recipients = getaddresses(sum((headers.get(key, []) for key in ("to", "cc", "bcc")), []))
    sender = getaddresses(headers.get("from", []))
    sent_at, thread_id = int(message["internalDate"]), message.get("threadId")
    if (row["recipient"].lower() not in {address.lower() for _, address in recipients}
            or [address.lower() for _, address in sender] != [row["account"]]
            or sent_at < row["created_at"] * 1000 or sent_at > int(time.time() * 1000) + 60000
            or not valid_id(thread_id)):
        raise BridgeError("unavailable")
    return sent_at, ident, thread_id


AMBIGUOUS = object()


def recipient_subject_match(reader, row):
    """One Sent message to the draft's recipient with its subject after it was created, None for none,
    AMBIGUOUS for several or for a search hit where only one of the two values matches."""
    match = None
    partial = False
    for ident in reader.recipient_subject_ids(row["recipient"], row["subject"], row["created_at"]):
        message = reader.message(ident)
        if not isinstance(message, dict) or message.get("id") != ident or not isinstance(message.get("labelIds"), list):
            raise unavailable("recipient_subject_match.message")
        if "SENT" not in message["labelIds"]:
            continue
        sent_at = int(message["internalDate"])
        if not row["created_at"] * 1000 <= sent_at <= int(time.time() * 1000) + 60000:
            continue
        headers = message.get("payload", {}).get("headers", [])
        to = [header["value"] for header in headers if header["name"].lower() == "to"]
        subjects = [str(make_header(decode_header(header["value"]))) for header in headers if header["name"].lower() == "subject"]
        same_to = [address.lower() for _, address in getaddresses(to)] == [row["recipient"].lower()]
        same_subject = subjects == [row["subject"]]
        if not (same_to and same_subject):
            partial = partial or same_to or same_subject
            continue
        thread_id = message.get("threadId")
        if not valid_id(thread_id):
            raise unavailable("recipient_subject_match.thread_id")
        if match is not None:
            return AMBIGUOUS
        match = sent_at, ident, thread_id
    if match is None and partial:
        return AMBIGUOUS
    return match


def reply_checked(reader, evidence, recipient):
    sent_at, ident, thread_id = evidence
    thread = reader.thread(thread_id)
    if not isinstance(thread, dict) or thread.get("id") != thread_id or not isinstance(thread.get("messages"), list):
        raise BridgeError("unavailable")
    messages = thread["messages"]
    if not any(message.get("id") == ident for message in messages):
        raise BridgeError("unavailable")
    replies = []
    for message in messages:
        labels = message.get("labelIds", [])
        if message.get("threadId") != thread_id or not isinstance(labels, list):
            raise BridgeError("unavailable")
        received = int(message["internalDate"])
        if received > sent_at and not {"DRAFT", "SENT", "TRASH", "SPAM", "CHAT"}.intersection(labels):
            headers = message.get("payload", {}).get("headers", [])
            froms = getaddresses([header["value"] for header in headers if header["name"].lower() == "from"])
            automated = any(header["name"].lower() == "auto-submitted" and header["value"].lower() != "no" for header in headers)
            if not automated and [address.lower() for _, address in froms] == [recipient.lower()]:
                replies.append(received)
    return min(replies) // 1000 if replies else None


def from_header(mail) -> str:
    headers = mail.get_all("From", [])
    if len(headers) > 1 or (headers and headers[0].defects):
        raise VerificationError("sender")
    return str(headers[0]) if headers else ""


def verify_draft(stored: object, row: dict) -> tuple[str, bool, str]:
    """Verify all editable fields of the bridge's single plain-text draft."""
    if not isinstance(stored, dict) or stored.get("id") != row["draft_id"]:
        raise VerificationError("draft_id")
    message = stored.get("message")
    if not isinstance(message, dict):
        raise VerificationError("message")
    return verify_message(message, row, "DRAFT")


def verify_message(message: dict, row: dict, label: str) -> tuple[str, bool, str]:
    labels, encoded, message_id = message.get("labelIds"), message.get("raw"), message.get("id")
    incompatible = "SENT" if label == "DRAFT" else "DRAFT"
    if not isinstance(labels, list) or label not in labels or incompatible in labels or "TRASH" in labels:
        raise VerificationError("labels")
    if not isinstance(message_id, str) or not GMAIL_ID.fullmatch(message_id):
        raise VerificationError("message_id")
    if not isinstance(encoded, str) or len(encoded) > 1_000_000:
        raise VerificationError("raw")
    check = "raw"
    try:
        raw = base64.b64decode(encoded + "=" * (-len(encoded) % 4), altchars=b"-_", validate=True)
        check = "mime"
        mail = BytesParser(policy=policy.default).parsebytes(raw)
        check = "sender"
        sender = from_header(mail)
        if label == "DRAFT":
            if not sender and "From" in mail:
                raise VerificationError("sender")
            expected_from = row["draft_from"]
            if expected_from is not None:
                sender_matches = sender == expected_from
            else:
                sender_matches = (
                    not sender
                    or [address.casefold() for _, address in getaddresses([sender])] == [row["account"].casefold()]
                )
            if not sender_matches:
                raise VerificationError("sender")
        check = "mime"
        if mail.is_multipart() or mail.get_content_type() != "text/plain":
            raise VerificationError("content_type")
        if mail.get_content_charset() != "utf-8":
            raise VerificationError("charset")
        if mail.get_all("Content-Disposition", []) or mail.get_filename() is not None:
            raise VerificationError("attachment")
        if any(len(mail.get_all(name, [])) > 1 for name in ("Content-Type", "Content-Transfer-Encoding")):
            raise VerificationError("mime_headers")
        check = "to"
        if len(mail.get_all("To", [])) != 1 or str(mail["To"]) != row["recipient"]:
            raise VerificationError(check)
        check = "subject"
        if len(mail.get_all("Subject", [])) != 1 or str(mail["Subject"]) != row["subject"]:
            raise VerificationError(check)
        for header in ("Cc", "Bcc", "Reply-To"):
            check = header.lower().replace("-", "_")
            if mail.get_all(header, []):
                raise VerificationError(check)
        check = "body"
        body = mail.get_payload(decode=True).decode("utf-8")
        if content_hash(row["account"], row["recipient"], row["subject"], body) != row["content_sha256"]:
            raise VerificationError(check)
        if mail.defects:
            raise VerificationError("mime_defects")
    except (ValueError, TypeError, AttributeError, MessageError):
        raise VerificationError(check) from None
    marked = len(mail.get_all("Message-ID", [])) == 1 and str(mail["Message-ID"]) == "<" + tracking_marker(row) + ">"
    return message_id, marked, sender


def verify_unchanged_draft(stored, row):
    try:
        return verify_draft(stored, row)
    except BridgeError as error:
        raise BridgeError("gmail_changed_by_user") from error


def text_edit_mime(stored):
    encoded = stored["message"]["raw"]
    raw = base64.b64decode(encoded + "=" * (-len(encoded) % 4), altchars=b"-_", validate=True)
    separator = re.search(br"\r?\n\r?\n", raw)
    if separator is None:
        raise VerificationError("mime_headers")
    headers, payload = raw[:separator.end()], raw[separator.end():]
    mail = BytesParser(policy=policy.default).parsebytes(raw)
    return raw, headers, payload, mail


def text_edit_header_view(mail):
    """Addressing and content headers that a text edit must leave unchanged."""
    return {name: str(mail.get(name, "")).strip() for name in
            ("To", "Cc", "Bcc", "From", "Subject", "Content-Type", "Content-Transfer-Encoding")}


def edited_mime(headers, payload, mail, body):
    encoding = str(mail.get("Content-Transfer-Encoding", "7bit")).strip().lower()
    body = body.encode("utf-8")
    newline = b"\r\n" if b"\r\n" in headers else b"\n"
    if encoding == "base64":
        lines = payload.splitlines()
        width = len(lines[0]) if lines else 76
        if width < 4 or width % 4 or width > 998:
            raise VerificationError("transfer_encoding")
        encoded = base64.b64encode(body)
        formatted = newline.join(encoded[i:i + width] for i in range(0, len(encoded), width))
        return headers + formatted + (newline if formatted and payload.endswith(b"\n") else b"")
    if encoding == "quoted-printable":
        # Leave decoded line endings alone, including mixed line endings.
        return headers + quopri.encodestring(body, quotetabs=True)
    if encoding in ("7bit", "8bit", "binary"):
        return headers + body
    raise VerificationError("transfer_encoding")


def remove_exact(body, sentences):
    counts = [body.count(sentence) for sentence in sentences]
    if max(counts) != 1:
        raise BridgeError("invalid_text_edit")
    pattern = "(?:" + "|".join(map(re.escape, sentences)) + ") ?"
    return re.sub(pattern, "", body)


def replace_exact(body, pairs):
    edits = []
    for old, new in pairs:
        start = body.find(old)
        if start < 0:
            continue
        if body.find(old, start + 1) >= 0:
            raise BridgeError("invalid_text_edit")
        edits.append((start, start + len(old), new))
    parts = []
    end = 0
    for start, stop, new in sorted(edits):
        if start < end:
            raise BridgeError("invalid_text_edit")
        parts.extend((body[end:start], new))
        end = stop
    parts.append(body[end:])
    result = "".join(parts)
    if result == body:
        raise BridgeError("invalid_text_edit")
    return result


def text_edit_selection(edit):
    key = "replace_exact" if "replace_exact" in edit else "remove_exact"
    return {key: sorted(edit[key])}


def sha256(value):
    return hashlib.sha256(value).hexdigest()


def missing_response(error):
    return (isinstance(error, GmailHttpError) and error.status == 404) or any(
        isinstance(cause, HTTPError) and cause.code == 404 for cause in (error, error.__cause__))


def draft_absence(client, row: dict) -> str:
    """Use the exact known message and bytes to attribute Sent to this operation."""
    if row["message_id"]:
        try:
            message = client.read_message(row["message_id"])
            if message and message.get("id") == row["message_id"] and verify_message(message, row, "SENT")[0] == row["message_id"]:
                return "draft_sent"
        except GmailHttpError as error:
            if not missing_response(error):
                raise
        except Exception:
            pass
    return "draft_removed"


def public_receipt(row: dict, reused: bool = False) -> dict:
    verified = row["state"] in VERIFIED
    result = {"ok": verified, "state": "verified" if verified else row["state"],
              "attempt_id": row["attempt_id"], "account": row["account"],
              "content_sha256": row["content_sha256"], "reused": reused,
              "safe_to_retry": row["state"] == "rejected" and bool(row.get("safe_to_retry", False))}
    for key in ("draft_id", "message_id"):
        if row.get(key):
            result[key] = row[key]
    if row["state"] == "deleted_internal":
        return result | {"ok": True, "deleted_at": row["updated_at"]}
    if not verified:
        code = row.get("error_code") or ("uncertain" if row["state"] in ("pending", "uncertain") else "verification_failed")
        result.update(error_code=code, error=MESSAGES.get(code, MESSAGES["unavailable"]))
    return result


def rejected(code: str, request: dict | None = None) -> dict:
    response = {"ok": False, "state": "busy" if code in ("busy", "gmail_rate_limited") else "rejected",
                "error_code": code, "error": MESSAGES.get(code, MESSAGES["unavailable"]), "safe_to_retry": False}
    if request:
        for key in ("attempt_id", "account", "content_sha256"):
            if key in request:
                response[key] = request[key]
    return response


class Coordinator:
    def __init__(self, root: Path, account: str, receipt_dir: Path, client_factory=None,
                 helper_receipt_dir: Path | None = None, *, auto_mutations: bool = False, mx_resolver=mx_lookup):
        if not MAILBOX.fullmatch(account) or account != account.lower():
            raise BridgeError("invalid_request")
        self.root, self.account = root, account
        self.ledger = Ledger(receipt_dir)
        self.receipt_dir = receipt_dir
        self.helper_dir = helper_receipt_dir or Path.home() / ".local/share/report-gen/gmail-drafts"
        self.client_factory = client_factory or (lambda: ReportGenClient(root))
        self.mx_resolver = mx_resolver
        self.auto_mutations = auto_mutations
        self.blocked_until = 0.0
        self.backoff_seconds = 0

    def _rate_limited(self, request, *, safe=False):
        return rejected("gmail_rate_limited", request) | {
            "retry_after": max(1, math.ceil(self.blocked_until - time.monotonic())),
            "safe_to_retry": safe,
            "bridge_version": BRIDGE_VERSION,
        }

    def _record_backoff(self, error):
        now = time.monotonic()
        if now > self.blocked_until + 900:
            self.backoff_seconds = 0
        self.backoff_seconds = min(900, max(30, self.backoff_seconds * 2))
        self.blocked_until = now + (error.retry_after or self.backoff_seconds)

    def _authenticated_client(self, *, force_refresh=False):
        client = self.client_factory()
        with gmail_errors():
            try:
                client.authenticate(self.account, force_refresh=force_refresh)
            except (BridgeError, HTTPError, OperationTimeout):
                raise
            except Exception:
                raise BridgeError("authentication_failed") from None
        return client

    def _recipient_mx_rejection(self, request):
        domain = recipient_domain(request["recipient"])
        retryable = False
        if domain is not None and all(DNS_LABEL.fullmatch(label) for label in domain.split(".")):
            try:
                targets = self.mx_resolver(domain)
                if targets and "." not in targets and "" not in targets and any(
                        all(MX_LABEL.fullmatch(label) for label in target.removesuffix(".").lower().split("."))
                        for target in targets):
                    return None
            except (OSError, ValueError):
                retryable = True
        return rejected("recipient_mx_missing", request) | {
            "safe_to_retry": True, "recipient_dns_retryable": retryable,
        }

    @contextmanager
    def _writer_lock(self):
        # Same physical locks used by the existing host pipeline and helper.
        private_directory(self.helper_dir)
        with file_lock(self.root / ".local/pipeline-gmail.lock"), file_lock(self.helper_dir / ".gmail.lock"):
            yield

    def _early_replace_receipt(self, request):
        if request and request["operation"] == "replace" and request.get("in_place_only") is True:
            try:
                if self.ledger.replacement_source_is_clear(request):
                    return {"replacement_pending": False}
            except (OSError, sqlite3.Error):
                pass
        return {}

    def handle(self, data: object, *, confirm_missing=None) -> dict:
        request = None
        writer_entered = False
        try:
            request = validate_request(data, self.account)
            if (request["operation"] in ("replace", "delete") and request.get("origin") != "manual"
                    and not self.auto_mutations):
                return rejected("auto_mutations_disabled", request)
            if request["operation"] == "status":
                row = self.ledger.get(self.account, request["case_key"])
                return public_receipt(row, reused=True) if row else rejected("not_found", request)
            if "deletion_draft_id" in request and not request["verify_draft"]:
                return self._read_deletion(request)
            if (time.monotonic() < self.blocked_until
                    and (request["operation"] != "sync" or request["scan_sent"])):
                # Local receipts and metadata-only sync do not consume Gmail quota.
                safe = request["operation"] == "sent_search"
                if request["operation"] == "delete":
                    row = self.ledger.get(self.account, request["case_key"], request["attempt_id"])
                    safe = bool(row and row["state"] in VERIFIED)
                elif request["operation"] == "create":
                    safe = not (self.ledger.get(self.account, request["case_key"], active=True)
                                or self.ledger.get(self.account, request["case_key"], request["attempt_id"]))
                return self._rate_limited(request, safe=safe) | self._early_replace_receipt(request)
            if request["operation"] == "track":
                return self._track(request) | {"bridge_version": BRIDGE_VERSION}
            if request["operation"] == "sync":
                return self._sync(request)
            if request["operation"] == "sent_search":
                return self._sent_search(request)
            with self._writer_lock():
                writer_entered = True
                if request["operation"] in ("delete_confirmed", "preview_confirmed_delete"):
                    return self._confirmed_delete(request)
                if "deletion_draft_id" in request:
                    return self._read_deletion(request)
                if "confirm_missing" in request:
                    return self._read_missing(request, confirm_missing)
                if "replacement_draft_id" in request:
                    return self._read_replacement(request)
                if request["operation"] == "read_draft":
                    return self._read_text_edit(request)
                if request["operation"] == "replace":
                    return self._replace(request)
                if request["operation"] == "delete":
                    return self._delete(request)
                return self._write_or_reconcile(request)
        except GmailHttpError as error:
            if error.code == "gmail_rate_limited":
                self._record_backoff(error)
                safe = getattr(error, "safe_to_retry", request["operation"] in ("create", "sent_search"))
                result = self._rate_limited(request, safe=safe)
                if request["operation"] == "sync":
                    result["messages_checked"] = error.messages_checked
                return result | getattr(error, "replacement_receipt", {})
            return self._failure(request, error.code) | getattr(error, "replacement_receipt", {})
        except BridgeError as error:
            if error.code == "busy" and not writer_entered:
                return self._failure(request, error.code) | self._early_replace_receipt(request)
            return self._failure(request, error.code) | getattr(error, "replacement_receipt", {})
        except (OSError, sqlite3.Error):
            return self._failure(request, "storage_failed")
        except Exception as error:
            # Never return a provider exception, request, body, path or token.
            log_unavailable("handle", error)
            return self._failure(request, "unavailable")

    def _failure(self, request: dict | None, code: str) -> dict:
        if request is not None and request["operation"] in (
                "track", "sync", "sent_search", "delete_confirmed", "preview_confirmed_delete"):
            return rejected(code, request) | {"bridge_version": BRIDGE_VERSION}
        if (request is None or request["operation"] in ("status", "replace", "delete", "read_draft")
                or "deletion_draft_id" in request or "confirm_missing" in request):
            return rejected(code, request)
        try:
            row = self.ledger.get(self.account, request["case_key"], request["attempt_id"])
            if row:
                # A failed read/lock cannot turn an existing create into a safe retry.
                result = public_receipt(row, reused=True)
                if request["operation"] == "reconcile":
                    state = "verification_failed" if row["draft_id"] else "uncertain"
                    result.update(ok=False, state=state, safe_to_retry=False, error_code=code,
                                  error=MESSAGES.get(code, MESSAGES["unavailable"]))
                return result
            if request["operation"] == "create":
                safe = code in {"busy", "authentication_failed", "account_mismatch", "gmail_auth_failed", "gmail_permission_denied"}
                return public_receipt(self.ledger.reject(request, code, safe))
        except Exception:
            pass
        return rejected(code, request)

    def _sent_search(self, request):
        try:
            return self._sent_search_page(request, self._authenticated_client().tracking)
        except GmailHttpError as error:
            if error.status != 401:
                raise
        return self._sent_search_page(request, self._authenticated_client(force_refresh=True).tracking)

    def _sent_search_page(self, request, reader):
        recipient = request.get("recipient")
        domain = request.get("recipient_domain")
        target = recipient if recipient is not None else "@" + domain
        # Keep Gmail's domain syntax and quote local parts with search punctuation.
        if recipient is not None and not re.fullmatch(r"[a-z0-9._+%-]+", recipient.rsplit("@", 1)[0]):
            target = f'"{target}"'
        query = f"in:sent {{to:{target} cc:{target} bcc:{target}}}"
        if request.get("since"):
            query += f' after:{request["since"]}'
        limit = request.get("limit", SENT_SEARCH_LIMIT)
        token = request.get("page_token")
        page = reader.sent_search_page(query, limit, token)
        entries, next_token = page.get("messages", []), page.get("nextPageToken")
        if (not isinstance(entries, list) or len(entries) > limit
                or (next_token is not None and (not isinstance(next_token, str) or not next_token
                                                or len(next_token) > 2048 or next_token == token))):
            raise BridgeError("unavailable")
        results = []
        for entry in entries:
            ident = entry.get("id") if isinstance(entry, dict) else None
            if not valid_id(ident):
                raise BridgeError("unavailable")
            message = reader.message(ident)
            if message is None:
                continue
            if message.get("id") != ident or not isinstance(message.get("labelIds"), list):
                raise BridgeError("unavailable")
            if "SENT" not in message["labelIds"]:
                continue
            headers = {}
            for header in message.get("payload", {}).get("headers", []):
                headers.setdefault(header["name"].lower(), []).append(header["value"])
            addresses = {key: list(dict.fromkeys(address.lower() for _, address in getaddresses(headers.get(key, []))
                                                  if valid_search_mailbox(address)))
                         for key in ("to", "cc", "bcc")}
            if not any(address == recipient if recipient is not None else address.rsplit("@", 1)[1] == domain
                       for address in chain.from_iterable(addresses.values())):
                continue
            sent_at, thread_id = int(message["internalDate"]), message.get("threadId")
            if not valid_id(thread_id) or sent_at <= 0:
                raise BridgeError("unavailable")
            if sent_at < request.get("since", 0) * 1000:
                continue
            subject = headers.get("subject", [""])[0]
            results.append({"message_id": ident, "thread_id": thread_id, "sent_at": sent_at, "subject": subject, **addresses})
        return {"ok": True, "state": "searched", "account": self.account, "messages": results,
                "next_page_token": next_token, "bridge_version": BRIDGE_VERSION}

    def _legacy_sources(self):
        filenames = re.compile(r"(?:gmail\.v[0-9]+|gmail-sent)\.[A-Za-z0-9_.-]+\.json\Z")
        for name, directory in (("bridge", self.receipt_dir), ("helper", self.helper_dir)):
            if not directory.is_dir() or directory.is_symlink():
                continue
            for path in sorted(directory.glob("*.json")):
                if filenames.fullmatch(path.name) or HASH.fullmatch(path.stem):
                    yield path, name, None
        cases = self.root / "cases"
        if not cases.is_dir() or cases.is_symlink():
            return
        for case in sorted(cases.iterdir()):
            if case.is_symlink() or not case.is_dir() or not SOURCE_REF.fullmatch(case.name):
                continue
            for path in sorted(case.glob("gmail*.json")):
                if filenames.fullmatch(path.name):
                    yield path, "report-gen", case

    def _legacy_receipt(self, path, source, case, scopes):
        if case is None:
            return legacy_receipt(path, source, self.account)
        if case not in scopes:
            scope = receipt_object(case / "source.librebugbounty.json")
            if not (host(scope.get("host")) or host(scope.get("domain"))):
                derived = receipt_object(case / "finding.json").get("derived")
                if isinstance(derived, dict):
                    scope["host"] = derived.get("host")
            scopes[case] = scope
        return legacy_receipt(path, source, self.account, case.name, scopes[case])

    def _sync(self, request):
        start = request["offset"]
        limit = request.get("limit", SYNC_PAGE)
        budget = SyncBudget(request.get("message_budget", 200))
        stream = chain(self.ledger.sync_receipts(self.account), self._legacy_sources())
        page = list(islice(stream, start, start + limit + 1))
        receipts, scopes = [], {}
        client = None
        errors = 0
        position = 0
        for source in page[:limit]:
            row = self._legacy_receipt(*source, scopes) if isinstance(source, tuple) else source
            if not row:
                position += 1
                continue
            if request["scan_sent"] and row["status"] == "draft" and not row.get("_replacing"):
                try:
                    if client is None:
                        client = self._authenticated_client()
                    row.update(scoped_sent(client.tracking, row, budget))
                except SyncBudgetExhausted:
                    if receipts or not request.get("fresh_run", True):
                        break  # Retry this receipt with the next run's full budget.
                    # A single receipt can exceed even the full budget. Preserve its draft status.
                    errors += 1
                except GmailHttpError as error:
                    error.messages_checked = budget.used
                    raise
                except OperationTimeout:
                    raise
                except Exception:
                    if client is None:
                        raise
                    errors += 1
            row.pop("_recipient", None)
            row.pop("_replacing", None)
            receipts.append(row)
            position += 1
        return {"ok": True, "state": "synced", "account": self.account, "bridge_version": BRIDGE_VERSION,
                "receipts": receipts, "checked": len(receipts), "messages_checked": budget.used, "errors": errors,
                "next_offset": start + position if len(page) > position else None}

    def _track(self, request, *, locked=False):
        row = self.ledger.get(self.account, request["case_key"], request["attempt_id"])
        if not locked and self._text_journal_to_settle(row):
            with self._writer_lock():
                self._settle_text_journal(request["case_key"], request["attempt_id"])
            row = self.ledger.get(self.account, request["case_key"], request["attempt_id"])
        if row and row["content_sha256"] != request["content_sha256"]:
            if replay := self._text_edit_replay(row, old_digest=request["content_sha256"]):
                return self._text_edit_recovery_reply(replay, "gmail_text_edit_replay")
        if (not row or row["content_sha256"] != request["content_sha256"] or row["state"] not in VERIFIED
                or not valid_id(row["draft_id"]) or not valid_id(row["message_id"])):
            return rejected("not_found", request)
        if entry := self.ledger.replacement(row, pending_only=True):
            if not self._known_text_edit_target(row, entry):
                return rejected("replacement_pending", request)
            if locked:
                return self._resume_text_edit(row, entry)
            with self._writer_lock():
                return self._track(request, locked=True)
        return self._track_draft(self._authenticated_client(), row)

    def _track_draft(self, client, row, *, draft_absent=False):
        reader = client.tracking
        result = {key: row[key] for key in ("attempt_id", "account", "content_sha256", "draft_id")}
        draft = None if draft_absent else reader.draft(row["draft_id"], raw=True)
        if draft is not None:
            draft_message = draft.get("message", {})
            labels = draft_message.get("labelIds")
            if draft.get("id") != row["draft_id"] or not isinstance(labels, list) or "SENT" in labels:
                raise BridgeError("unavailable")
            if "DRAFT" in labels and "TRASH" not in labels:
                message_id, _, sender = verify_unchanged_draft(draft, row)
                self.ledger.observe_verified_draft(row, message_id, sender)
                return result | {"ok": True, "state": "exists"}
            if "TRASH" not in labels:
                raise BridgeError("unavailable")
        original = reader.message(row["message_id"])
        matches = []
        if original is not None:
            evidence = sent_evidence(original, row["message_id"], row, False)
            if evidence is not None:
                matches.append(evidence)
        marked = row["state"] == "verified_marked"
        if marked:
            for ident in reader.matching_ids(tracking_marker(row)) - {row["message_id"]}:
                evidence = sent_evidence(reader.message(ident), ident, row, True)
                if evidence is None:
                    raise BridgeError("unavailable")
                matches.append(evidence)
        if not matches:
            trashed = draft is not None or (original is not None and "TRASH" in original["labelIds"])
            if trashed and not draft_absent:
                return result | {"ok": True, "state": "deleted"}
            if original is not None and not trashed:
                raise BridgeError("unavailable")
            evidence = recipient_subject_match(reader, row)
            # Treat a missing draft with no Sent counterpart as deleted by the operator. A doubtful match stays open.
            if evidence is AMBIGUOUS:
                return result | {"ok": True, "state": "unresolved"}
            if evidence is None:
                return result | {"ok": True, "state": "deleted"}
            sent_match = "recipient_subject"
        else:
            evidence = min(matches)
            sent_match = "draft_message_id" if evidence[1] == row["message_id"] else "lbb_marker"
        sent_at, ident, thread_id = evidence
        result |= {"ok": True, "state": "sent", "sent_at": sent_at // 1000, "message_id": ident, "thread_id": thread_id,
                   "sent_match": sent_match}
        if draft_absent:
            return result
        try:
            result["answered_at"] = reply_checked(reader, evidence, row["recipient"])
            result["reply_checked"] = True
        except GmailHttpError as error:
            if error.code == "gmail_rate_limited":
                raise
            result.update(reply_checked=False, error_code=error.code)
        except Exception:
            result["reply_checked"] = False
        return result

    def _replacement_draft(self, client, row, check_thread=True, expected_id=None, id_error="gmail_changed_by_user",
                           allow_missing=False):
        """Resolve the exact draft and require complete label evidence before writing."""
        ident = row["draft_id"]
        try:
            stored = client.read(ident)
        except Exception as error:
            if not missing_response(error):
                raise
            stored = None
        if stored is None:
            if allow_missing:
                # Require a missing draft resource and a successful check of its exact message ID.
                original = client.tracking.message(row["message_id"])
                if original is not None:
                    if original.get("id") == row["message_id"] and "SENT" in original.get("labelIds", []):
                        raise BridgeError("already_sent")
                    raise BridgeError("replacement_read_unavailable")
                return None
            raise BridgeError(self._replacement_absence(client, row))
        message = stored.get("message")
        if stored.get("id") != ident or not isinstance(message, dict) or not valid_id(message.get("id")):
            raise VerificationError("draft_metadata")
        labels = message.get("labelIds")
        if not isinstance(labels, list):
            raise VerificationError("labels")
        if "SENT" in labels:
            raise BridgeError("already_sent")
        if "DRAFT" not in labels or "TRASH" in labels:
            raise BridgeError("draft_missing")
        if expected_id is not None and message["id"] != expected_id:
            raise BridgeError(id_error)
        if not check_thread:
            return stored
        thread_id = message.get("threadId")
        if not valid_id(thread_id):
            raise BridgeError("replacement_read_unavailable")
        try:
            thread = client.tracking.thread(thread_id)
        except GmailHttpError:
            raise
        except BridgeError as error:
            raise BridgeError("replacement_read_unavailable") from error
        if not thread or thread.get("id") != thread_id or not isinstance(thread.get("messages"), list):
            raise BridgeError("replacement_read_unavailable")
        members = thread["messages"]
        if any(not isinstance(member, dict) or not isinstance(member.get("labelIds"), list) for member in members):
            raise BridgeError("replacement_read_unavailable")
        if any("SENT" in member["labelIds"] for member in members):
            raise BridgeError("already_sent")
        if not any(member.get("id") == message["id"] and "DRAFT" in member["labelIds"] for member in members):
            raise BridgeError("replacement_read_unavailable")
        return stored

    def _replacement_absence(self, client, row):
        try:
            ident = row["message_id"]
            original = client.tracking.message(ident) if valid_id(ident) else None
            if original and original.get("id") == ident and "SENT" in original.get("labelIds", []):
                return "already_sent"
            # Gmail can retain the LBB Message-ID after changing its own message ID.
            if row["state"] == "verified_marked" and client.tracking.matching_ids(tracking_marker(row)):
                return "already_sent"
        except GmailHttpError:
            raise
        except BridgeError:
            # Absence of the draft is established even without permission to search Sent.
            pass
        return "draft_missing"

    def _check_draft_revision(self, client, row, message_id):
        # Gmail has no conditional drafts.update/delete. A save in the milliseconds
        # between this GET and the write can still win the race and be overwritten.
        stored = self._replacement_draft(client, row, check_thread=False, expected_id=message_id)
        verify_unchanged_draft(stored, row)

    def _replace(self, request):
        if "text_edit" in request:
            return self._replace_exact_text(request) if request.get("in_place_only") else self._replace_text_edit(request)
        row = self.ledger.get(self.account, request["case_key"], active=True)
        entry = self.ledger.replacement(row) if row else None
        expected = request.get("expected_content_sha256")
        pending = entry is not None and entry["phase"] != "done"
        if not row or row["state"] not in VERIFIED or not valid_id(row["draft_id"]) or not valid_id(row["message_id"]):
            return rejected("draft_not_verified", request) | {"replacement_pending": pending}
        if pending and entry["phase"] in ("deleting", "deleted", "creating", "created"):
            return rejected("legacy_replacement_pending", request)
        if pending and entry["phase"].startswith("text_"):
            return rejected("replacement_pending", request)
        if request["draft_id"] != row["draft_id"] or expected not in (None, row["content_sha256"]):
            if old := self._text_edit_replay(row, old_digest=expected, old_draft_id=request["draft_id"]):
                return self._text_edit_recovery_reply(old, "gmail_text_edit_replay")
        matches = entry is not None and (entry["old_draft_id"], entry["content_sha256"], entry["fingerprint"]) == (
            request["draft_id"], request["content_sha256"], request["fingerprint"])
        replay = matches and not pending and entry["draft_id"] == row["draft_id"] and row["content_sha256"] == request["content_sha256"]
        if pending and not matches:
            return rejected("replacement_pending", request)
        if (request["draft_id"] != row["draft_id"] and not replay
                or expected is not None and expected != (entry["old_content_sha256"] if replay else row["content_sha256"])):
            return rejected("draft_not_verified", request) | {"replacement_pending": pending}
        original = json.loads(entry["old_receipt"]) if pending or replay else row
        original_message_id = original.get("verified_message_id") or original["message_id"]
        if request.get("expected_message_id", original_message_id) != original_message_id:
            return rejected("gmail_changed_by_user", request) | {"replacement_pending": pending or replay}
        phase = entry["phase"] if pending else None
        if replay and entry["draft_id"] != entry["old_draft_id"]:
            return rejected("legacy_replacement_pending", request)
        if phase in (None, "updating") and row["content_sha256"] != request["content_sha256"]:
            if rejection := self._recipient_mx_rejection(request):
                return rejection | {"replacement_pending": pending}
        try:
            client = self._authenticated_client()

            target = row | {key: request[key] for key in ("recipient", "subject", "body", "content_sha256", "fingerprint")}
            old_message_id = row["verified_message_id"] or row["message_id"]
            if phase == "updating" and entry["message_id"] is not None:
                old_message_id = entry["message_id"]
            if phase in (None, "updating"):
                same_content = row["content_sha256"] == target["content_sha256"]
                stored = self._replacement_draft(client, row,
                    expected_id=entry["message_id"] if replay else old_message_id if phase is None else None)
                if same_content:
                    message_id, _, _ = verify_unchanged_draft(stored, row)
                    return public_receipt(row | {"message_id": message_id}, reused=True)

            raw = client.encode(target["recipient"], target["subject"], target["body"])
            sender = from_header(BytesParser(policy=policy.default).parsebytes(raw, headersonly=True))
            if not sender and row["draft_from"]:
                raw = policy.SMTP.fold_binary("From", row["draft_from"]) + raw
            target["draft_from"] = sender or row["draft_from"]
            raw = ("Message-ID: <" + tracking_marker(row) + ">\r\n").encode("ascii") + raw

            if phase == "updating":
                try:
                    message_id, marked, sender = verify_draft(stored, target)
                except BridgeError:
                    pass
                else:
                    return public_receipt(self.ledger.finish_replacement(row, entry, target, message_id, marked, sender), reused=True)
            if phase in (None, "updating"):
                message_id, _, _ = verify_unchanged_draft(stored, row)
                if message_id != old_message_id:
                    raise BridgeError("gmail_changed_by_user")

        except BridgeError as error:
            if not pending and not replay:
                error.replacement_receipt = {"replacement_pending": False}
            raise

        if not pending:
            entry = self.ledger.begin_replacement(row, request, old_message_id)
        if entry["phase"] == "updating":
            try:
                self._check_draft_revision(client, row, old_message_id)
            except BridgeError as error:
                if not pending:
                    self.ledger.replacement_phase(entry, "done")
                    error.replacement_receipt = {"replacement_pending": False}
                raise
            self._update_replacement_draft(client, row, entry, raw, "updated")
        target["draft_id"] = entry["draft_id"] or row["draft_id"]
        try:
            stored = self._replacement_draft(client, target | {"message_id": entry["message_id"] or row["message_id"]},
                                             check_thread=False, expected_id=entry["message_id"] if entry["phase"] == "updated" else None)
            message_id, marked, sender = verify_draft(stored, target)
        except BridgeError as error:
            if isinstance(error, GmailHttpError) or error.code in ("already_sent", "draft_missing", "gmail_changed_by_user"):
                raise
            return rejected("verification_failed", request) | {"state": "verification_failed"}
        except Exception:
            error = VerificationError("readback")
            return rejected(error.code, request) | {"state": "verification_failed"}
        return public_receipt(self.ledger.finish_replacement(row, entry, target, message_id, marked, sender), reused=pending)

    def _update_replacement_draft(self, client, row, entry, raw, phase):
        try:
            message_id = client.update(row["draft_id"], raw)
        except BridgeError as error:
            if error.code == "draft_missing":
                self._replacement_draft(client, row)
            if error.code == "update_unsupported":
                self.ledger.replacement_phase(entry, "done")
                error.replacement_receipt = {"replacement_pending": False}
            raise
        self.ledger.replacement_phase(entry, phase, row["draft_id"], message_id)

    def _known_text_edit_target(self, row, entry):
        return (row is not None and row["state"] in VERIFIED and entry is not None
                and entry["phase"] in ("text_created", "text_deleting")
                and (entry["old_draft_id"], entry["old_content_sha256"]) == (row["draft_id"], row["content_sha256"])
                and valid_id(row["draft_id"]) and valid_id(row["message_id"])
                and valid_id(entry["draft_id"]) and entry["draft_id"] != row["draft_id"]
                and (entry["phase"] == "text_created"
                     or (valid_id(entry["message_id"]) and entry["message_id"] != row["message_id"])))

    def _text_journal_to_settle(self, row):
        """Return an open text-edit journal entry that no resume path can reach."""
        if row is None or not valid_id(row["draft_id"]) or not valid_id(row["message_id"]):
            return None
        entry = self.ledger.replacement(row, pending_only=True)
        if (entry is None or (entry["old_draft_id"], entry["old_content_sha256"]) != (row["draft_id"], row["content_sha256"])
                or not json.loads(entry["old_receipt"]).get("text_edit")):
            return None
        if entry["phase"] == "text_creating" and row["state"] in VERIFIED and entry["draft_id"] is None:
            return entry
        if (entry["phase"] in ("text_created", "text_deleting") and row["state"] == "uncertain"
                and row["error_code"] == "gmail_changed_by_user"
                and valid_id(entry["draft_id"]) and entry["draft_id"] != row["draft_id"]
                and valid_id(entry["message_id"]) and entry["message_id"] != row["message_id"]):
            return entry
        return None

    def _settle_text_journal(self, case_key, attempt_id):
        # The caller holds the writer lock.
        row = self.ledger.get(self.account, case_key, attempt_id)
        if not (entry := self._text_journal_to_settle(row)):
            return row
        client = self._authenticated_client()
        if entry["phase"] == "text_creating":
            self._recover_text_creating(client, row, entry)
        else:
            self._recover_discarded_text_edit(client, row, entry)
        return self.ledger.get(self.account, case_key, attempt_id)

    def _recover_text_creating(self, client, row, entry):
        """A crash after Gmail create leaves no replacement ID. Find the copy by its preserved Message-ID."""
        audit = json.loads(entry["old_receipt"])["text_edit"]
        if row["state"] == "verified_marked":
            rfc822_id = tracking_marker(row)
        else:
            # Without the LBB marker, only the audited original headers give the Message-ID.
            stored = self._replacement_draft(client, row, check_thread=False, expected_id=row["message_id"])
            raw, _, _, mail = text_edit_mime(stored)
            values = mail.get_all("Message-ID", [])
            if sha256(raw) != audit["raw_sha256"] or len(values) != 1:
                raise BridgeError("replacement_pending")
            rfc822_id = str(values[0]).strip()
            if not (rfc822_id.startswith("<") and rfc822_id.endswith(">")):
                raise BridgeError("replacement_pending")
            rfc822_id = rfc822_id[1:-1]
        known = self.ledger.text_edit_draft_ids(row) | {row["draft_id"]}
        target = row | {"content_sha256": entry["content_sha256"], "body": remove_exact(row["body"], audit["remove_exact"])}
        matches = []
        for draft_id, message_id in sorted(client.find_drafts(rfc822_id).items()):
            if draft_id in known or message_id == row["message_id"]:
                continue
            candidate = target | {"draft_id": draft_id, "message_id": message_id}
            try:
                self._verify_text_edit_target(client, candidate, row["message_id"], audit)
            except BridgeError as error:
                if error.code not in ("verification_failed", "gmail_invalid_readback", "gmail_changed_by_user",
                                      "draft_missing", "already_sent"):
                    raise
                continue
            matches.append((draft_id, message_id))
        if len(matches) > 1:
            raise BridgeError("uncertain")
        if matches:
            # Continue with the normal readback, guarded delete and booking.
            self.ledger.replacement_phase(entry, "text_created", *matches[0])
        else:
            # Gmail never stored the edited copy. The original stays the verified receipt.
            self.ledger.replacement_phase(entry, "done")

    def _recover_discarded_text_edit(self, client, row, entry):
        """The operator changed the replacement after its readback and then discarded it."""
        old = json.loads(entry["old_receipt"])
        audit = old["text_edit"]
        if (old.get("state") not in VERIFIED
                or (old.get("draft_id"), old.get("message_id"), old.get("content_sha256")) !=
                (row["draft_id"], row["message_id"], row["content_sha256"])):
            return
        try:
            stored = client.read(entry["draft_id"])
        except Exception as error:
            if not missing_response(error):
                raise
            stored = None
        if stored is not None or client.tracking.message(entry["message_id"]) is not None:
            return
        try:
            self._check_text_edit_sent(client, row)
            original = self._replacement_draft(client, row, expected_id=row["message_id"])
            raw, _, _, _ = text_edit_mime(original)
        except GmailHttpError:
            raise
        except BridgeError:
            return  # Without the unchanged, unsent original, the attempt keeps its conflict state.
        if sha256(raw) == audit["raw_sha256"]:
            self.ledger.restore_text_edit_original(row, entry, old, "replacement_discarded")

    def _text_edit_replay(self, row, *, old_digest, old_draft_id=None):
        if row["state"] not in VERIFIED:
            return None
        entry = self.ledger.replacement(row)
        if (entry and entry["phase"] == "done" and (entry["draft_id"], entry["message_id"], entry["content_sha256"]) ==
                (row["draft_id"], row["message_id"], row["content_sha256"])
                and old_digest in (None, entry["old_content_sha256"])
                and old_draft_id in (None, entry["old_draft_id"])):
            old = json.loads(entry["old_receipt"])
            if old.get("text_edit"):
                return old

    def _text_edit_recovery_reply(self, row, code):
        binding = {key: row[key] for key in ("attempt_id", "account", "content_sha256", "draft_id", "message_id")}
        return rejected(code, binding) | binding | {"text_edit_recovery": True}

    def _resume_text_edit(self, row, entry):
        # The original request already authorized this journaled edit. The calling operation
        # has a different receipt contract, so it gets a reason bound to its original draft.
        old = json.loads(entry["old_receipt"])
        audit = old["text_edit"]
        try:
            body = remove_exact(old["body"], audit["remove_exact"])
            result = self._finish_text_edit(self._authenticated_client(), row, entry, body, audit, recovering=True)
        except GmailHttpError as error:
            if error.code == "gmail_rate_limited":
                raise
            code = error.code
        except BridgeError as error:
            code = error.code
        except OperationTimeout:
            code = "replacement_read_unavailable"
        else:
            code = "gmail_text_edit_replay" if result["ok"] else result["error_code"]
        return self._text_edit_recovery_reply(row, code)

    def _text_edit_attempt(self, request, edit, old_digest):
        row = self.ledger.get(self.account, request["case_key"], edit["attempt_id"])
        if not row or row["state"] not in VERIFIED or not valid_id(row["draft_id"]) or not valid_id(row["message_id"]):
            raise BridgeError("already_sent" if row and row["error_code"] == "draft_sent" else "draft_not_verified")
        entry = self.ledger.replacement(row)
        binding = request["draft_id"], edit["message_id"], old_digest
        selection = text_edit_selection(edit)
        if entry and entry["phase"] != "done":
            exact_pending = (entry["phase"] in TEXT_UPDATE_PHASES and "replace_exact" in selection
                             and (entry["old_draft_id"], entry["old_content_sha256"]) == (request["draft_id"], old_digest))
            if ((self._known_text_edit_target(row, entry) or exact_pending)
                    and binding == (row["draft_id"], row["message_id"], row["content_sha256"])):
                old = json.loads(entry["old_receipt"])
                saved = old["text_edit"]
                if (binding == (old["draft_id"], old["message_id"], old["content_sha256"])
                        and all(saved.get(key) == value for key, value in selection.items())):
                    return row, old, saved, entry
            raise BridgeError("replacement_pending")
        if binding == (row["draft_id"], row["message_id"], row["content_sha256"]):
            return row, row, None, None

        # A completed bridge commit can outlive an interrupted application bind.
        if old := self._text_edit_replay(row, old_digest=old_digest, old_draft_id=request["draft_id"]):
            saved = old["text_edit"]
            if (binding == (old["draft_id"], old["message_id"], old["content_sha256"])
                    and all(saved.get(key) == value for key, value in selection.items())):
                return row, old, saved, None
        if request["draft_id"] == row["draft_id"] and edit["message_id"] != row["message_id"]:
            raise BridgeError("gmail_message_id_mismatch")
        raise BridgeError("draft_not_verified")

    def _text_edit_source(self, client, row):
        stored = self._replacement_draft(client, row, expected_id=row["message_id"], id_error="gmail_message_id_mismatch")
        verify_unchanged_draft(stored, row)
        self._check_text_edit_sent(client, row)
        return text_edit_mime(stored)

    def _check_text_edit_sent(self, client, row):
        reader = client.tracking
        with _log_unexpected("check_text_edit_sent.matching_ids"):
            marked = reader.matching_ids(tracking_marker(row))
        if marked:
            raise BridgeError("already_sent")
        with _log_unexpected("check_text_edit_sent.recipient_subject_match"):
            match = recipient_subject_match(reader, row)
        if match is not None:
            raise BridgeError("already_sent")

    def _guard_text_edit_original(self, client, row, entry, audit, *, recovering=False, final=False):
        try:
            if not final:
                self._check_text_edit_sent(client, row)
            stored = self._replacement_draft(client, row, check_thread=not final, expected_id=row["message_id"],
                                             allow_missing=recovering)
            if stored is not None:
                encoded = stored["message"].get("raw")
                try:
                    raw = base64.b64decode(encoded + "=" * (-len(encoded) % 4), altchars=b"-_", validate=True)
                except (ValueError, TypeError):
                    raise BridgeError("gmail_changed_by_user") from None
                if sha256(raw) != audit["raw_sha256"]:
                    raise BridgeError("gmail_changed_by_user")
            return stored
        except BridgeError as error:
            if error.code in ("gmail_changed_by_user", "already_sent", "draft_missing"):
                self.ledger.keep_additional_text_draft(entry, error.code)
            raise

    def _verify_text_edit_target(self, client, target, old_message_id, audit):
        stored = self._replacement_draft(client, target, check_thread=False, expected_id=target["message_id"],
                                         id_error="gmail_invalid_readback")
        message_id, marked, sender = verify_draft(stored, target)
        raw, headers, _, mail = text_edit_mime(stored)
        same_id = message_id == old_message_id
        # Gmail regenerates transport headers on save; compare addressing and content headers only.
        headers_differ = sha256(headers) != audit["headers_sha256"] and text_edit_header_view(mail) != audit.get("header_view", text_edit_header_view(mail))
        decoded = mail.get_payload(decode=True) or b""
        body_differ = audit["body_sha256"] not in (sha256(decoded), sha256(decoded.replace(b"\r\n", b"\n")))
        if same_id or headers_differ or body_differ:
            with suppress(OSError):
                print(f"text_edit_readback same_id={same_id} headers_differ={headers_differ} body_differ={body_differ}", file=sys.stderr)
            raise VerificationError("text_edit_readback")
        raw_sha256 = sha256(raw)
        expected_raw_sha256 = audit.get("replacement_raw_sha256")
        if expected_raw_sha256 is not None and raw_sha256 != expected_raw_sha256:
            raise VerificationError("text_edit_raw")
        return message_id, marked, sender, raw_sha256

    def _uncertain_text_edit(self, row, error, recovering):
        code = "gmail_changed_by_user" if error.code in ("verification_failed", "gmail_invalid_readback") else error.code
        return public_receipt(self.ledger.update(row, "uncertain", error_code=code), reused=recovering)

    def _retry_text_edit_readback(self, readback):
        for backoff in (1, 2, None):
            try:
                return readback()
            except GmailHttpError as error:
                if not (error.code == "gmail_rate_limited" or 500 <= error.status < 600):
                    raise
                delay = error.retry_after or 0
                if backoff is None or delay > 5:
                    raise
            except (TimeoutError, URLError) as error:
                if isinstance(error, URLError) and not isinstance(error.reason, TimeoutError):
                    raise
                if backoff is None:
                    raise BridgeError("replacement_read_unavailable") from error
                delay = 0
            except BridgeError as error:
                if error.code != "text_edit_readback_stale":
                    raise
                if backoff is None:
                    raise BridgeError("replacement_read_unavailable") from error
                delay = 0
            time.sleep(max(backoff, delay))

    def _recheck_text_edit_target(self, client, row, entry, target, audit, recovering, *, original_present=False):
        try:
            self._verify_text_edit_target(client, target, row["message_id"], audit)
        except BridgeError as error:
            if error.code == "draft_missing" and original_present:
                self.ledger.replacement_phase(entry, "done")
                raise
            if error.code not in ("verification_failed", "gmail_invalid_readback", "already_sent", "draft_missing",
                                  "gmail_changed_by_user"):
                raise
            return self._uncertain_text_edit(row, error, recovering)

    def _read_text_edit(self, request):
        if "remove_exact" in request:
            self._settle_text_journal(request["case_key"], request["attempt_id"])
        row, old, saved, pending = self._text_edit_attempt(request, request, request["content_sha256"])
        if saved and "replace_exact" in request:
            # Preview the journaled source. Only replace verifies or updates the live draft.
            return public_receipt(old, reused=True) | {"status": "DRAFT", "body": old["body"],
                "raw_sha256": saved["raw_sha256"], "target_body_sha256": saved["body_sha256"]}
        if not pending:
            client = self._authenticated_client()
            raw, headers, _, mail = self._text_edit_source(client, row)
            if saved and sha256(headers) != saved["headers_sha256"]:
                raise BridgeError("gmail_changed_by_user")
            if not saved:
                return public_receipt(old) | {"status": "DRAFT", "body": mail.get_payload(decode=True).decode("utf-8"),
                    "raw_sha256": sha256(raw)}
        # A pending preview uses the original journaled content. Apply checks the live replacement and records any conflict.
        return public_receipt(old, reused=True) | {"status": "DRAFT", "body": old["body"], "raw_sha256": saved["raw_sha256"]}

    def _replace_exact_text(self, request):
        edit = request["text_edit"]
        row, old, audit, pending = self._text_edit_attempt(request, edit, request["expected_content_sha256"])
        if (request["recipient"], request["subject"]) != (old["recipient"], old["subject"]):
            raise BridgeError("invalid_text_edit")
        if audit is None and (rejection := self._recipient_mx_rejection(request)):
            return rejection

        new_body = request["body"]
        body_hash = sha256(new_body.encode("utf-8"))
        if audit is not None:
            if pending and request["content_sha256"] != pending["content_sha256"]:
                raise BridgeError("replacement_pending")
            if body_hash != audit["body_sha256"] or edit["raw_sha256"] != audit["raw_sha256"]:
                raise BridgeError("replacement_pending" if pending else "gmail_changed_by_user")

        client = self._authenticated_client()
        old_id = request["expected_message_id"]
        stored = self._replacement_draft(client, row, expected_id=None if pending else row["message_id"])
        message_id = stored["message"]["id"]
        self._check_text_edit_sent(client, row)
        target = row | {"body": new_body, "content_sha256": request["content_sha256"]}
        if audit and message_id != old_id:
            if pending and pending["phase"] == "text_updated" and message_id != pending["message_id"]:
                raise BridgeError("gmail_changed_by_user")
            try:
                if pending:
                    return self._finish_exact_text(row, pending, target, stored, audit, reused=True)
                self._verify_exact_text_readback(stored, target, old_id, audit)
            except VerificationError as error:
                raise BridgeError("gmail_changed_by_user") from error
            return self._exact_text_receipt(row, audit, reused=True)

        # A retry may write only against the exact original revision and bytes.
        verify_unchanged_draft(stored, row)
        raw, headers, payload, mail = text_edit_mime(stored)
        if sha256(raw) != edit["raw_sha256"]:
            raise BridgeError("gmail_changed_by_user")
        body = mail.get_payload(decode=True).decode("utf-8")
        if replace_exact(body, edit["replace_exact"]) != new_body:
            raise BridgeError("invalid_text_edit")
        new_raw = edited_mime(headers, payload, mail, new_body)
        if BytesParser(policy=policy.default).parsebytes(new_raw).get_payload(decode=True) != new_body.encode("utf-8"):
            raise VerificationError("transfer_encoding")
        if audit is None:
            audit = text_edit_selection(edit) | {"raw_sha256": edit["raw_sha256"], "headers_sha256": sha256(headers),
                "header_view": text_edit_header_view(BytesParser(policy=policy.default).parsebytes(headers + b"\r\n")),
                "old_body_sha256": sha256(body.encode("utf-8")), "body_sha256": body_hash}
        entry = pending or self.ledger.begin_replacement(row, request | {"fingerprint": row["fingerprint"]},
                                                         old_id, "text_updating", audit)
        try:
            current = self._replacement_draft(client, row, check_thread=False, expected_id=old_id)
            if sha256(text_edit_mime(current)[0]) != audit["raw_sha256"]:
                raise BridgeError("gmail_changed_by_user")
        except BridgeError:
            if not pending:
                self.ledger.replacement_phase(entry, "done")
            raise
        self._update_replacement_draft(client, row, entry, new_raw, "text_updated")
        # Gmail can briefly still serve the old revision right after the PUT; retry instead of reading it as a user edit.
        stored = self._retry_text_edit_readback(lambda: self._replacement_draft(
            client, target, check_thread=False, expected_id=entry["message_id"], id_error="text_edit_readback_stale"))
        return self._finish_exact_text(row, entry, target, stored, audit, reused=pending is not None)

    def _verify_exact_text_readback(self, stored, target, old_id, audit):
        message_id, marked, sender = verify_draft(stored, target)
        _, _, _, mail = text_edit_mime(stored)
        # Gmail regenerates transport headers (Message-ID, Date, MIME boundaries) on every save, so compare the
        # addressing and content headers and the decoded body with normalised line endings instead of raw bytes.
        body = (mail.get_payload(decode=True) or b"").replace(b"\r\n", b"\n")
        expected = target["body"].encode("utf-8").replace(b"\r\n", b"\n")
        same_id, body_differ = message_id == old_id, body != expected
        headers_differ = text_edit_header_view(mail) != audit.get("header_view", text_edit_header_view(mail))
        if same_id or body_differ or headers_differ:
            with suppress(OSError):
                print(f"text_edit_readback same_id={same_id} headers_differ={headers_differ} body_differ={body_differ}", file=sys.stderr)
            raise VerificationError("text_edit_readback")
        return message_id, marked, sender

    def _finish_exact_text(self, row, entry, target, stored, audit, *, reused):
        message_id, marked, sender = self._verify_exact_text_readback(stored, target, row["message_id"], audit)
        updated = self.ledger.finish_replacement(row, entry, target, message_id, marked, sender)
        return self._exact_text_receipt(updated, audit, reused=reused)

    def _exact_text_receipt(self, row, audit, *, reused):
        return public_receipt(row, reused=reused) | {key: audit[key] for key in ("old_body_sha256", "body_sha256")}

    def _replace_text_edit(self, request):
        edit = request["text_edit"]
        row, old, saved, pending = self._text_edit_attempt(request, edit, request["expected_content_sha256"])
        if (request["recipient"], request["subject"]) != (old["recipient"], old["subject"]):
            raise BridgeError("invalid_text_edit")
        if saved is None and (rejection := self._recipient_mx_rejection(request)):
            return rejection
        client = self._authenticated_client()
        if pending:
            if (edit["raw_sha256"] != saved["raw_sha256"] or request["content_sha256"] != pending["content_sha256"]
                    or sha256(request["body"].encode("utf-8")) != saved["body_sha256"]):
                raise BridgeError("replacement_pending")
            return self._finish_text_edit(client, row, pending, request["body"], saved, recovering=True)
        raw, headers, payload, mail = self._text_edit_source(client, row)
        body = old["body"] if saved else mail.get_payload(decode=True).decode("utf-8")
        if edit["raw_sha256"] != (saved["raw_sha256"] if saved else sha256(raw)):
            raise BridgeError("gmail_changed_by_user")
        body_sha256 = sha256(request["body"].encode("utf-8"))
        if remove_exact(body, edit["remove_exact"]) != request["body"]:
            raise BridgeError("invalid_text_edit")
        if saved:
            if (row["content_sha256"] != request["content_sha256"] or body_sha256 != saved["body_sha256"]
                    or sha256(headers) != saved["headers_sha256"]):
                raise BridgeError("gmail_changed_by_user")
            return public_receipt(row, reused=True) | {
                key: saved[key] for key in ("old_body_sha256", "body_sha256")}

        new_raw = edited_mime(headers, payload, mail, request["body"])
        if BytesParser(policy=policy.default).parsebytes(new_raw).get_payload(decode=True) != request["body"].encode("utf-8"):
            raise VerificationError("transfer_encoding")
        audit = {"raw_sha256": edit["raw_sha256"], "headers_sha256": sha256(headers),
                 "old_body_sha256": sha256(body.encode("utf-8")), "body_sha256": body_sha256,
                 "remove_exact": sorted(edit["remove_exact"])}
        entry = self.ledger.begin_replacement(row, request, row["message_id"], "text_creating", audit)
        try:
            created = client.create(new_raw)
        except GmailHttpError as error:
            if error.refused:
                self.ledger.replacement_phase(entry, "done")
            raise
        draft_id = created.get("draft_id")
        if not valid_id(draft_id) or draft_id == row["draft_id"]:
            raise BridgeError("uncertain")
        created_message = created.get("message_id")
        created_message = created_message if valid_id(created_message) else None
        self.ledger.replacement_phase(entry, "text_created", draft_id, created_message)
        return self._finish_text_edit(client, row, entry, request["body"], audit)

    def _finish_text_edit(self, client, row, entry, body, audit, *, recovering=False):
        allow_missing_original = recovering and entry["phase"] == "text_deleting"
        original = self._guard_text_edit_original(client, row, entry, audit, recovering=allow_missing_original)
        target = row | {key: entry[key] for key in ("draft_id", "message_id", "content_sha256")} | {"body": body}
        try:
            message_id, marked, sender, raw_sha256 = self._retry_text_edit_readback(
                lambda: self._verify_text_edit_target(client, target, row["message_id"], audit))
        except BridgeError as error:
            if error.code == "draft_missing" and original is not None:
                self.ledger.replacement_phase(entry, "done")
            if not recovering or error.code not in ("verification_failed", "gmail_invalid_readback", "already_sent",
                                                    "gmail_changed_by_user"):
                raise
            return self._uncertain_text_edit(row, error, recovering)
        target["message_id"] = message_id
        if "replacement_raw_sha256" not in audit:
            audit = audit | {"replacement_raw_sha256": raw_sha256}
            old = json.loads(entry["old_receipt"])
            old["text_edit"] = audit
            self.ledger.replacement_phase(entry, "text_deleting", target["draft_id"], message_id, old_receipt=json.dumps(old))

        original = self._guard_text_edit_original(client, row, entry, audit, recovering=allow_missing_original, final=True)
        if failure := self._retry_text_edit_readback(lambda: self._recheck_text_edit_target(
                client, row, entry, target, audit, recovering, original_present=original is not None)):
            return failure

        if original is not None:
            def final_checks():
                current = self._guard_text_edit_original(client, row, entry, audit, recovering=allow_missing_original, final=True)
                failure = self._recheck_text_edit_target(
                    client, row, entry, target, audit, recovering, original_present=current is not None)
                return current, failure

            # Repeat both reads after backoff. The last Gmail call before DELETE must verify the replacement.
            original, failure = self._retry_text_edit_readback(final_checks)
            if failure:
                return failure
            if original is not None:
                client.delete(row["draft_id"])
                if failure := self._retry_text_edit_readback(
                        lambda: self._recheck_text_edit_target(client, row, entry, target, audit, recovering)):
                    return failure
        updated = self.ledger.finish_replacement(row, entry, target, message_id, marked, sender)
        return public_receipt(updated, reused=recovering) | {key: audit[key] for key in ("old_body_sha256", "body_sha256")}

    def _delete(self, request):
        row = self.ledger.get(self.account, request["case_key"], request["attempt_id"])
        if (not row or row["draft_id"] != request["draft_id"] or row["content_sha256"] != request["content_sha256"]
                or not valid_id(row["message_id"])):
            return rejected("not_verified", request)
        if row["state"] == "deleted_internal":
            return public_receipt(row, reused=True)
        pending = row["state"] == "delete_readback_pending"
        if not pending and row["state"] not in VERIFIED:
            return rejected("not_verified", request)
        if self.ledger.replacement(row, pending_only=True):
            return rejected("replacement_pending", request)

        try:
            client = self._authenticated_client()
            if not pending:
                message_id = row["verified_message_id"] or row["message_id"]
                try:
                    draft = self._replacement_draft(client, row, expected_id=message_id)
                except BridgeError as error:
                    if error.code in ("verification_failed", "replacement_read_unavailable"):
                        raise BridgeError("not_verified") from error
                    raise
                verify_unchanged_draft(draft, row)
                self._check_draft_revision(client, row, message_id)
                client.delete(row["draft_id"])
                # Persist the acknowledged DELETE before trying its readback.
                row = self.ledger.update(row, "delete_readback_pending", message_id=message_id)
        except GmailHttpError as error:
            error.safe_to_retry = not pending
            raise
        if client.tracking.draft(row["draft_id"]) is not None:
            return rejected("delete_readback_pending", request)
        return public_receipt(self.ledger.update(row, "deleted_internal"), reused=pending)

    def _confirmed_delete(self, request):
        draft_id, recipient = request["draft_id"], request["expected_recipient"]
        expected_message_id = request.get("expected_message_id")
        if not self.ledger.has_draft_origin(self.account, draft_id):
            raise BridgeError("not_lbb_draft")
        prior = self.ledger.confirmed_deletion(self.account, draft_id)
        if prior and prior["recipient"] != recipient:
            raise BridgeError("recipient_mismatch")
        if prior:
            if prior["phase"] == "deleted":
                return self._confirmed_delete_receipt(prior, expected_message_id, reused=True)
            if prior["phase"] == "sent":
                self._check_confirmed_delete_revision(prior, expected_message_id)
                return self._confirmed_deletion_sent(request, json.loads(prior["sent_evidence"]))

        client = self._authenticated_client()
        stored = client.read(draft_id)
        if stored is None and prior:
            self._check_confirmed_delete_revision(prior, expected_message_id)
            row = self.ledger.draft_origin(self.account, draft_id)
            if evidence := self._track_confirmed_deletion(client, row, prior):
                return self._confirmed_deletion_sent(request, evidence)
            receipt = self.ledger.finish_confirmed_deletion(self.account, draft_id)
            return self._confirmed_delete_receipt(receipt, expected_message_id, reused=True)
        message = confirmed_draft_message(stored, draft_id)
        if expected_message_id is not None and message["id"] != expected_message_id:
            raise BridgeError("gmail_changed_by_user")
        try:
            raw, _, _, mail = text_edit_mime(stored)
            to = mail.get_all("To", [])
            addresses = [address.addr_spec.lower() for header in to for address in header.addresses]
            if (len(to) != 1 or to[0].defects or addresses != [recipient]
                    or mail.get_all("Cc") or mail.get_all("Bcc")):
                raise BridgeError("recipient_mismatch")
            subjects = mail.get_all("Subject", [])
            if len(subjects) != 1 or subjects[0].defects:
                raise BridgeError("not_lbb_draft")
            subject = str(subjects[0])
        except (TypeError, KeyError, ValueError, MessageError, AttributeError):
            raise BridgeError("not_lbb_draft") from None
        if request["operation"] == "preview_confirmed_delete":
            return {"ok": True, "state": "preview", "draft_id": draft_id, "recipient": recipient,
                    "message_id": message["id"], "subject": subject, "account": self.account}

        backup_id = self._save_confirmed_delete_backup(raw)
        stored = client.tracking.draft(draft_id)
        current = confirmed_draft_message(stored, draft_id)
        if current["id"] != expected_message_id:
            raise BridgeError("gmail_changed_by_user")
        # DELETE takes only the draft ID. A Gmail save between this read and DELETE can still replace the backed-up version.
        self.ledger.begin_confirmed_deletion(self.account, draft_id, expected_message_id, recipient, backup_id)
        try:
            self.ledger.dispatch_confirmed_deletion(self.account, draft_id)
            client.delete(draft_id)
            receipt = self.ledger.finish_confirmed_deletion(self.account, draft_id)
        except GmailHttpError:
            self.ledger.reset_rejected_deletion(self.account, draft_id)
            raise
        except Exception as error:
            log_unavailable("confirmed_delete", error)
            return rejected("uncertain", request) | {"state": "uncertain", "draft_id": draft_id, "backup_id": backup_id}
        return self._confirmed_delete_receipt(receipt, expected_message_id, reused=False)

    def _confirmed_delete_receipt(self, receipt, expected_message_id, *, reused):
        if expected_message_id is not None and receipt["message_id"] != expected_message_id:
            raise BridgeError("gmail_changed_by_user")
        return {"ok": True, "state": "deleted_internal", "reused": reused,
                **{key: receipt[key] for key in ("account", "draft_id", "message_id", "recipient", "backup_id", "deleted_at")}}

    def _check_confirmed_delete_revision(self, prior, expected_message_id):
        if expected_message_id is None:
            raise BridgeError("delete_readback_pending")
        if expected_message_id != prior["message_id"]:
            raise BridgeError("gmail_changed_by_user")

    def _track_confirmed_deletion(self, client, row, prior, *, confirm_deleted=False):
        if row is None or row["state"] in ("deleted_internal", "sent"):
            raise BridgeError("delete_tracking_unresolved")
        if self.ledger.replacement(row, pending_only=True):
            raise BridgeError("replacement_pending")
        tracked = row | {"message_id": prior["message_id"], "recipient": prior["recipient"]}
        if (row["state"] not in VERIFIED or row["message_id"] != prior["message_id"]
                or row["recipient"] != prior["recipient"]):
            backup_id = prior["backup_id"]
            if not re.fullmatch(r"draft-[a-z0-9_]+\.eml", backup_id):
                raise BridgeError("delete_tracking_unresolved")
            path = self.receipt_dir / "confirmed-deletions" / backup_id
            mail = BytesParser(policy=policy.default).parsebytes(path.read_bytes(), headersonly=True)
            subjects = mail.get_all("Subject", [])
            if len(subjects) != 1 or subjects[0].defects:
                raise BridgeError("delete_tracking_unresolved")
            tracked["subject"] = str(subjects[0])
            if mail.get_all("Message-ID") == ["<" + tracking_marker(row) + ">"]:
                tracked["state"] = "verified_marked"
        evidence = self._track_draft(client, tracked, draft_absent=True)
        if evidence["state"] == "sent":
            evidence["recipient"] = tracked["recipient"]
            self.ledger.mark_confirmed_deletion_sent(self.account, row["draft_id"], evidence)
            return evidence
        if not confirm_deleted and (prior["phase"] != "dispatched" or evidence["state"] != "deleted"):
            raise BridgeError("delete_tracking_unresolved")
        return None

    def _confirmed_deletion_sent(self, request, evidence):
        if any(key in request and request[key] != evidence[key] for key in ("attempt_id", "content_sha256")):
            raise BridgeError("not_found")
        return rejected("draft_sent", request) | {"tracking": evidence}

    def _save_confirmed_delete_backup(self, raw):
        directory = self.receipt_dir / "confirmed-deletions"
        private_directory(directory)
        fd, path = tempfile.mkstemp(prefix="draft-", suffix=".eml", dir=directory)
        with os.fdopen(fd, "wb") as stream:
            stream.write(raw)
            stream.flush()
            os.fsync(stream.fileno())
        for parent in (directory, self.receipt_dir):
            parent_fd = os.open(parent, os.O_RDONLY | os.O_DIRECTORY)
            try:
                os.fsync(parent_fd)
            finally:
                os.close(parent_fd)
        return Path(path).name

    def _read_deletion(self, request):
        row = self.ledger.get(self.account, request["case_key"], request["attempt_id"])
        if not row or (row["draft_id"], row["content_sha256"]) != (request["deletion_draft_id"], request["content_sha256"]):
            raise BridgeError("not_found")
        if row["state"] == "deleted_internal":
            return public_receipt(row, reused=True)
        if self.ledger.replacement(row, pending_only=True):
            raise BridgeError("replacement_pending")
        prior = self.ledger.confirmed_deletion(self.account, row["draft_id"])
        if prior and prior["phase"] in ("deleting", "dispatched", "sent"):
            if not request["verify_draft"]:
                return public_receipt(row, reused=True) | {"ok": True, "state": "delete_readback_pending"}
            if prior["phase"] == "sent":
                return self._confirmed_deletion_sent(request, json.loads(prior["sent_evidence"]))
            client = self._authenticated_client()
            stored = client.tracking.draft(row["draft_id"])
            if stored is not None:
                if prior["phase"] == "dispatched":
                    current = confirmed_draft_message(stored, row["draft_id"])
                    if current["id"] != prior["message_id"]:
                        self.ledger.discard_confirmed_deletion(self.account, row["draft_id"])
                        raise BridgeError("gmail_changed_by_user")
                raise BridgeError("delete_readback_pending")
            confirm_deleted = "confirm_deleted" in request
            if evidence := self._track_confirmed_deletion(client, row, prior, confirm_deleted=confirm_deleted):
                return self._confirmed_deletion_sent(request, evidence)
            self.ledger.finish_confirmed_deletion(self.account, row["draft_id"], confirm_deleted=confirm_deleted)
            row = self.ledger.get(self.account, request["case_key"], request["attempt_id"])
            return public_receipt(row, reused=True)
        if "confirm_deleted" in request:
            raise BridgeError("delete_tracking_unresolved")
        if request["verify_draft"]:
            if row["state"] not in VERIFIED:
                raise BridgeError("not_verified")
            stored = self._replacement_draft(self._authenticated_client(), row, expected_id=row["message_id"])
            verify_unchanged_draft(stored, row)
        return public_receipt(row, reused=True)

    def _read_missing(self, request, confirm_missing):
        if request["commit_missing"] and confirm_missing is None:
            raise BridgeError("invalid_request")
        row = self.ledger.get(self.account, request["case_key"], request["attempt_id"])
        if not row or (row["draft_id"], row["message_id"], row["content_sha256"]) != (
                request["confirm_missing"], request["expected_message_id"], request["content_sha256"]):
            raise BridgeError("not_lbb_draft")
        settled = row["state"] == "missing_external" and row["missing_evidence"] is not None
        if row["state"] not in VERIFIED and not settled:
            raise BridgeError("not_verified")
        if self.ledger.replacement(row, pending_only=True):
            raise BridgeError("replacement_pending")
        if self.ledger.confirmed_deletion(self.account, row["draft_id"]):
            raise BridgeError("delete_tracking_unresolved")

        reader = self._authenticated_client().tracking
        if reader.draft(row["draft_id"]) is not None:
            raise BridgeError("draft_present")
        message = reader.message(row["message_id"])
        if message is not None:
            code = "draft_sent" if "SENT" in message.get("labelIds", []) else "gmail_message_present"
            raise BridgeError(code)
        # A sent copy can have a new Gmail ID and a rewritten Message-ID.
        legacy_settled = settled and json.loads(row["missing_evidence"]).get("legacy_unmarked") is True
        if row["state"] == "verified_marked" or (settled and not legacy_settled):
            marker = tracking_marker(row)
            try:
                matches = reader.matching_ids(marker)
            except GmailHttpError:
                raise
            except BridgeError as error:
                raise BridgeError("sent_check_unavailable") from error
            if not isinstance(matches, set):
                raise BridgeError("sent_check_unavailable")
            if matches:
                raise BridgeError("draft_sent")
        else:
            # Drafts from before tracking markers carry no marker: any Sent message to the same
            # recipient since the draft was created blocks the confirmation (stricter than subject matching).
            try:
                legacy = reader.recipient_sent_ids(row["recipient"], row["created_at"])
            except GmailHttpError:
                raise
            except BridgeError as error:
                raise BridgeError("sent_check_unavailable") from error
            if not isinstance(legacy, set):
                raise BridgeError("sent_check_unavailable")
            if legacy:
                raise BridgeError("ambiguous_sent")
            # Without a marker a recipient edited in Gmail is invisible to the recipient search:
            # any Sent message with the same subject since the draft was created also blocks.
            try:
                same_subject = reader.subject_sent_ids(row["subject"], row["created_at"])
            except GmailHttpError:
                raise
            except BridgeError as error:
                raise BridgeError("sent_check_unavailable") from error
            if not isinstance(same_subject, set):
                raise BridgeError("sent_check_unavailable")
            if same_subject:
                raise BridgeError("ambiguous_sent")
            marker = None
        try:
            sent = recipient_subject_match(reader, row)
        except GmailHttpError:
            raise
        except BridgeError as error:
            raise BridgeError("sent_check_unavailable") from error
        if sent is AMBIGUOUS:
            raise BridgeError("ambiguous_sent")
        if sent is not None:
            raise BridgeError("draft_sent")

        evidence = {"checked_at": int(time.time()), "draft_absent": True, "message_absent": True,
                    "sent_matches": 0, "sent_rfc822_message_id": marker, "sent_recipient_subject_matches": 0,
                    **({} if marker is not None else {"legacy_unmarked": True, "sent_recipient_matches": 0, "sent_subject_matches": 0})}
        operator = request["operator"]
        preview = {key: row[key] for key in ("account", "attempt_id", "draft_id", "message_id", "content_sha256")} | {
            "ok": True, "state": "preview", "operator": operator, "readback": evidence,
        }
        if not request["commit_missing"]:
            return preview
        if settled:
            confirm_missing(preview)
        else:
            self.ledger.record_missing(row, evidence | {"operator": operator}, lambda: confirm_missing(preview))
        return preview | {"state": "missing_external"}

    def _read_replacement(self, request):
        row = self.ledger.get(self.account, request["case_key"], request["attempt_id"])
        entry = self.ledger.replacement(row) if row else None
        if entry and entry["phase"] != "done":
            code = "legacy_replacement_pending" if entry["phase"] in ("deleting", "deleted", "creating", "created") else "replacement_in_flight"
            raise BridgeError(code)
        if not row or row["state"] not in VERIFIED:
            raise BridgeError("replacement_read_unavailable")

        bound = (request["replacement_draft_id"], request["expected_message_id"], request["expected_content_sha256"])
        current = (row["draft_id"], row["message_id"], row["content_sha256"])
        if current == bound:
            stored = self._replacement_draft(self._authenticated_client(), row, expected_id=bound[1])
            verify_unchanged_draft(stored, row)
            return public_receipt(row, reused=True) | {"unchanged": True}

        # Only a closed journal for this exact source and target can authorize adoption.
        if (not entry or (entry["old_draft_id"], entry["old_content_sha256"], entry["content_sha256"], entry["fingerprint"]) !=
                (bound[0], bound[2], request["content_sha256"], request["fingerprint"])):
            raise BridgeError("replacement_read_unavailable")
        original = json.loads(entry["old_receipt"])
        if (original.get("verified_message_id") or original["message_id"]) != bound[1]:
            raise BridgeError("replacement_read_unavailable")
        if current != (entry["draft_id"], entry["message_id"], entry["content_sha256"]):
            raise BridgeError("gmail_changed_by_user")
        target = row | {key: request[key] for key in ("recipient", "subject", "body", "content_sha256", "fingerprint")}
        stored = self._replacement_draft(self._authenticated_client(), row, expected_id=entry["message_id"])
        verify_unchanged_draft(stored, target)
        return public_receipt(row, reused=True)

    def _write_or_reconcile(self, request: dict) -> dict:
        row = self.ledger.get(self.account, request["case_key"], request["attempt_id"])
        if row:
            if row["attempt_id"] != request["attempt_id"] or row["content_sha256"] != request["content_sha256"]:
                if request["operation"] == "reconcile":
                    if old := self._text_edit_replay(row, old_digest=request["content_sha256"]):
                        return self._text_edit_recovery_reply(old, "gmail_text_edit_replay")
                return rejected("case_locked", request)
            if row["state"] in ("deleted_internal", "missing_external"):
                return rejected("case_locked" if request["operation"] == "create" else "not_found", request)
            if row["state"] == "delete_readback_pending":
                return rejected("delete_readback_pending", request)
            if request["operation"] == "create":
                if row["fingerprint"] != request["fingerprint"]:
                    return rejected("case_locked", request)
                return public_receipt(row, reused=True)
            row = self._settle_text_journal(request["case_key"], request["attempt_id"])
            if entry := self.ledger.replacement(row, pending_only=True):
                if self._known_text_edit_target(row, entry):
                    return self._resume_text_edit(row, entry)
                return rejected("replacement_pending", request)
            if row["state"] == "rejected":
                return public_receipt(row, reused=True)
            if not row["draft_id"]:
                return public_receipt(self.ledger.update(row, "uncertain", error_code="uncertain"), reused=True)
        elif request["operation"] == "reconcile":
            return rejected("not_found", request)
        elif self.ledger.get(self.account, request["case_key"], active=True):
            return public_receipt(self.ledger.reject(request, "case_locked", safe=False))

        if row is None and (rejection := self._recipient_mx_rejection(request)):
            return rejection
        client = self._authenticated_client()

        if row is None:
            raw = client.encode(request["recipient"], request["subject"], request["body"])
            ident = hashlib.sha256(self.account.encode("utf-8") + b"\0" + raw).hexdigest()
            # A positive existing helper receipt blocks. Absence proves nothing
            # about other tools, other revisions, or sent mail.
            if (self.helper_dir / (ident + ".json")).exists():
                return public_receipt(self.ledger.reject(request, "known_receipt", safe=False))
            try:
                sender = from_header(BytesParser(policy=policy.default).parsebytes(raw, headersonly=True))
                row = self.ledger.reserve(request, draft_from=sender or None)
            except sqlite3.IntegrityError:
                return rejected("case_locked", request)
            try:
                marker = ("Message-ID: <" + tracking_marker(row) + ">\r\n").encode("ascii")
                result = client.create(marker + raw)
                ident = result.get("draft_id") if isinstance(result, dict) else None
                if not isinstance(ident, str) or not GMAIL_ID.fullmatch(ident):
                    raise ValueError()
            except GmailHttpError as error:
                state = "rejected" if error.refused else "uncertain"
                updated = self.ledger.update(row, state, error_code=error.code, safe_to_retry=error.refused)
                if error.code == "gmail_rate_limited":
                    self._record_backoff(error)
                    return self._rate_limited(request, safe=True)
                return public_receipt(updated)
            except Exception:
                return public_receipt(self.ledger.update(row, "uncertain", error_code="uncertain"))
            # Persist the known ID before any readback. A killed process or lost
            # socket response must never turn a real draft into a create retry.
            try:
                row = self.ledger.update(row, "verification_failed", draft_id=ident, error_code="verification_failed")
            except Exception:
                # Expose a known ID even if disk failure prevents persisting it.
                # The pre-POST pending record still blocks every later create.
                row.update(state="verification_failed", draft_id=ident, error_code="storage_failed")
                return public_receipt(row)

        reconcile = request["operation"] == "reconcile"
        try:
            try:
                stored = client.read(row["draft_id"])
            except Exception as error:
                if not reconcile or not missing_response(error):
                    raise
                stored = None
            if reconcile and stored is None:
                raise BridgeError(draft_absence(client, row))
            verify = verify_unchanged_draft if reconcile else verify_draft
            message_id, marked, sender = verify(stored, row)
        except Exception as error:
            if not isinstance(error, BridgeError):
                error = VerificationError("readback")
            code = error.code
            if isinstance(error, GmailHttpError) and error.code == "gmail_rate_limited":
                if reconcile:
                    raise
                self._record_backoff(error)
                updated = self.ledger.update(row, "verification_failed", error_code=code)
                return public_receipt(updated) | {"retry_after": self._rate_limited(request)["retry_after"]}
            if row["state"] in VERIFIED:
                return public_receipt(row, reused=True) | {"ok": False, "state": "verification_failed",
                    "error_code": code, "error": MESSAGES.get(code, MESSAGES["unavailable"])}
            return public_receipt(self.ledger.update(row, "verification_failed", error_code=code))
        verified = self.ledger.update(row, "verified_marked" if marked else "verified", message_id=message_id, draft_from=sender)
        return public_receipt(verified, reused=reconcile)


def decode_request(raw: bytes) -> dict:
    def no_duplicates(pairs):
        result = {}
        for key, value in pairs:
            if key in result:
                raise BridgeError("invalid_request")
            result[key] = value
        return result
    try:
        return json.loads(raw.decode("utf-8"), object_pairs_hook=no_duplicates,
                          parse_constant=lambda _: (_ for _ in ()).throw(BridgeError("invalid_request")))
    except (ValueError, UnicodeError, RecursionError):
        raise BridgeError("invalid_request") from None


def read_request(connection: socket.socket, timeout=None) -> dict:
    deadline = time.monotonic() + (READ_TIMEOUT if timeout is None else timeout)
    content = bytearray()
    while True:
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            raise BridgeError("invalid_request")
        connection.settimeout(remaining)
        part = connection.recv(min(8192, MAX_REQUEST + 1 - len(content)))
        if not part:
            raise BridgeError("invalid_request")
        content.extend(part)
        if len(content) > MAX_REQUEST:
            raise BridgeError("invalid_request")
        if b"\n" in part:
            line, _, extra = bytes(content).partition(b"\n")
            if extra:
                raise BridgeError("invalid_request")
            return decode_request(line)


@contextmanager
def operation_deadline(seconds: int = OPERATION_TIMEOUT):
    def expired(_signum, _frame):
        raise OperationTimeout()
    previous = signal.signal(signal.SIGALRM, expired)
    signal.setitimer(signal.ITIMER_REAL, seconds)
    try:
        yield
    finally:
        signal.setitimer(signal.ITIMER_REAL, 0)
        signal.signal(signal.SIGALRM, previous)


class Handler(socketserver.BaseRequestHandler):
    def handle(self):
        response = rejected("invalid_request")
        request = None
        try:
            # Same user on Linux host and DDEV; no other local user can submit.
            peer = self.request.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, struct.calcsize("3i"))
            _, peer_uid, _ = struct.unpack("3i", peer)
            if peer_uid != os.getuid():
                raise BridgeError("invalid_request")
            request = read_request(self.request)
            with operation_deadline():
                response = self.server.coordinator.handle(request, confirm_missing=self.confirm_missing)
        except Exception:
            if request is not None:
                try:
                    checked = validate_request(request, self.server.coordinator.account)
                    response = self.server.coordinator._failure(checked, "unavailable")
                except Exception:
                    pass
        try:
            limit = MAX_READ_RESPONSE if isinstance(request, dict) and request.get("operation") in ("read_draft", "sent_search") else MAX_RESPONSE
            self.send_response(response, limit)
        except (OSError, ValueError):
            pass  # The durable receipt remains available through status.

    def send_response(self, response, limit=MAX_RESPONSE):
        encoded = json.dumps(response, ensure_ascii=False, separators=(",", ":")).encode("utf-8") + b"\n"
        if len(encoded) > limit:
            encoded = json.dumps(rejected("unavailable")).encode("utf-8") + b"\n"
        self.request.settimeout(READ_TIMEOUT)
        self.request.sendall(encoded)

    def confirm_missing(self, preview):
        self.send_response(preview)
        confirmation = read_request(self.request, OPERATION_TIMEOUT)
        if not isinstance(confirmation, dict) or confirmation.keys() != {"commit_missing"} or confirmation["commit_missing"] is not True:
            raise BridgeError("invalid_request")


class Server(socketserver.UnixStreamServer):
    request_queue_size = 8

    def handle_error(self, request, client_address):
        # Socket errors must not dump a request or provider traceback to logs.
        pass


def serve(socket_path: Path, coordinator: Coordinator) -> None:
    private_directory(socket_path.parent)
    if socket_path.exists() or socket_path.is_symlink():
        info = socket_path.lstat()
        if not stat.S_ISSOCK(info.st_mode) or info.st_uid != os.getuid():
            raise BridgeError("unavailable")
        probe = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        probe.settimeout(0.5)
        try:
            probe.connect(str(socket_path))
        except ConnectionRefusedError:
            socket_path.unlink()
        else:
            raise BridgeError("busy")
        finally:
            probe.close()
    server = Server(str(socket_path), Handler)
    server.coordinator = coordinator
    socket_path.chmod(0o600)
    try:
        server.serve_forever(poll_interval=0.25)
    finally:
        server.server_close()
        socket_path.unlink(missing_ok=True)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--socket", required=True, type=Path)
    parser.add_argument("--report-gen-root", required=True, type=Path)
    parser.add_argument("--account", required=True)
    parser.add_argument("--receipt-dir", required=True, type=Path)
    parser.add_argument("--auto-mutations", choices=(0, 1), type=int, default=0,
                        help="Allow automatic draft replacement and deletion (default: 0).")
    args = parser.parse_args()
    os.umask(0o077)
    try:
        if not all(path.is_absolute() for path in (args.socket, args.report_gen_root, args.receipt_dir)):
            raise BridgeError("invalid_request")
        if not (args.report_gen_root / "src/report_gen/gmail.py").is_file() or not (args.report_gen_root / ".local").is_dir():
            raise BridgeError("unavailable")
        coordinator = Coordinator(args.report_gen_root, args.account, args.receipt_dir,
                                  auto_mutations=args.auto_mutations == 1)
        serve(args.socket, coordinator)
    except KeyboardInterrupt:
        return 0
    except Exception:
        print("The local Gmail draft bridge could not run. Check its private configuration.", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
