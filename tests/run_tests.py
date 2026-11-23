#!/usr/bin/env python3
"""Automated End-to-End Test Runner & Database Reset CLI for PSM System.

Examples:
  /lsiopy/bin/python3 tests/run_tests.py
  /lsiopy/bin/python3 tests/run_tests.py --suite auth,api,reports,diagnostics,ui,ai
  /lsiopy/bin/python3 tests/run_tests.py --snapshot baseline
  /lsiopy/bin/python3 tests/run_tests.py --reset
  /lsiopy/bin/python3 tests/run_tests.py --reset-transient
  /lsiopy/bin/python3 tests/run_tests.py --reset-exam-activity
"""

import argparse
import asyncio
from dataclasses import dataclass
import glob
import hashlib
import hmac
import os
import py_compile
import re
import socket
import sys
import tempfile
import time
from typing import Callable, Dict, List, Optional, Tuple
import urllib.parse

# Allow running both `python tests/run_tests.py` and `python -m tests.run_tests`
REPO_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if REPO_ROOT not in sys.path:
    sys.path.insert(0, REPO_ROOT)

from tests.cdp_browser import CdpSession
from tests.http_client import HttpResponse, SessionClient


DEFAULT_BASE_URL = "http://172.22.0.1:8080"
DEFAULT_AI_URL = "http://172.22.0.1:5005"
DEFAULT_CAM_PORT = 5002

ADMIN_CREDS = ("admin", "admin")
INVIG_CREDS = ("exam", "exam")
STUDENT_CREDS = ("demo1@student.uthm.edu.my", "1234")


@dataclass
class CaseResult:
    suite: str
    name: str
    passed: bool
    duration_ms: float
    detail: str


class SuiteRunner:
    def __init__(self, base_url: str, ai_url: str):
        self.base_url = base_url.rstrip("/")
        self.ai_url = ai_url.rstrip("/")
        self.results: List[CaseResult] = []

    def check(self, suite: str, name: str, fn: Callable[[], Optional[str]]) -> bool:
        t0 = time.perf_counter()
        try:
            detail = fn() or "OK"
            ms = round((time.perf_counter() - t0) * 1000, 1)
            self.results.append(CaseResult(suite, name, True, ms, detail))
            print(f"  [PASS] [{suite}] {name}: {detail} ({ms}ms)")
            return True
        except Exception as exc:
            ms = round((time.perf_counter() - t0) * 1000, 1)
            self.results.append(CaseResult(suite, name, False, ms, str(exc)))
            print(f"  [FAIL] [{suite}] {name}: {exc} ({ms}ms)")
            return False

    def new_logged_in_client(self, email: str, password: str) -> SessionClient:
        client = SessionClient(self.base_url)
        resp = client.login(email, password)
        assert "homepage.php" in resp.url, f"Login failed for {email}; landed on {resp.url}"
        return client


def assert_redirect_to(resp: HttpResponse, expected_substr: str, label: str) -> None:
    assert resp.status in (301, 302, 303), f"{label}: expected 302 redirect, got HTTP {resp.status}"
    assert expected_substr in resp.location, f"{label}: expected redirect containing '{expected_substr}', got '{resp.location}'"


def db_tool_call(admin: SessionClient, action: str, payload: Optional[Dict] = None, method: str = "POST") -> Dict:
    if method == "GET":
        resp = admin.get(f"api/api-test-db-tools.php?action={urllib.parse.quote(action)}", timeout=45)
    else:
        body = dict(payload or {})
        body["action"] = action
        resp = admin.post_json("api/api-test-db-tools.php", body, timeout=60)
    assert resp.status == 200, f"api-test-db-tools({action}) HTTP {resp.status}: {resp.text[:300]}"
    data = resp.json()
    assert data.get("status") == "success", f"api-test-db-tools({action}) failed: {data}"
    return data


# ---------------------------------------------------------------------------
# Suite 1: Authentication & RBAC
# ---------------------------------------------------------------------------
def run_auth_suite(runner: SuiteRunner) -> None:
    def test_unauthenticated_guards():
        anon = SessionClient(runner.base_url)
        for page in ("dashboard.php", "exam-scheduling.php", "test-suite.php"):
            r = anon.get(page, allow_redirects=False)
            assert_redirect_to(r, "index.php", f"Unauth {page}")
        api_r = anon.get("api/api-test-db-tools.php?action=status", allow_redirects=False)
        assert api_r.status == 401, f"Expected 401 JSON for unauth API, got {api_r.status}"
        return "Protected pages redirect to index.php; API returns 401"

    def test_invalid_login():
        anon = SessionClient(runner.base_url)
        r = anon.post_form("login.php", {"email": "admin", "password": "wrong_password_999"}, allow_redirects=False)
        assert "homepage.php" not in r.location, "Invalid credentials unexpectedly redirected to homepage"
        assert r.status in (200, 302), f"Unexpected login response status {r.status}"
        return "Invalid login rejected cleanly"

    def test_admin_access():
        admin = runner.new_logged_in_client(*ADMIN_CREDS)
        for page in ("dashboard.php", "exam-scheduling.php", "course-management.php", "test-suite.php"):
            r = admin.get(page, allow_redirects=False)
            assert r.status == 200, f"Admin denied {page} (HTTP {r.status})"
        st = db_tool_call(admin, "status", method="GET")
        return f"Admin verified across 4 core pages + DB API ({st['data']['table_count']} tables)"

    def test_invigilator_rbac():
        inv = runner.new_logged_in_client(*INVIG_CREDS)
        for allowed in ("exam-session-management.php", "invigilator-camera-status.php", "report.php", "attendance-logging-invigilator.php"):
            r = inv.get(allowed, allow_redirects=False)
            assert r.status == 200, f"Invigilator blocked from allowed page {allowed} (HTTP {r.status})"
        for blocked in ("exam-scheduling.php", "course-management.php", "test-suite.php"):
            r = inv.get(blocked, allow_redirects=False)
            assert_redirect_to(r, "access_denied", f"Invigilator on {blocked}")
        api_r = inv.get("api/api-test-db-tools.php?action=status", allow_redirects=False)
        assert api_r.status == 403, f"Expected 403 for invigilator on DB API, got {api_r.status}"
        return "Invigilator allowed 4 duty pages; blocked from Admin pages (access_denied) & API (403)"

    def test_student_rbac():
        stu = runner.new_logged_in_client(*STUDENT_CREDS)
        for allowed in ("exam-timetable-student.php", "register-course.php", "face-registration-student.php", "attendance-history.php"):
            r = stu.get(allowed, allow_redirects=False)
            assert r.status == 200, f"Student blocked from allowed page {allowed} (HTTP {r.status})"
        for blocked in ("dashboard.php", "exam-session-management.php", "test-suite.php"):
            r = stu.get(blocked, allow_redirects=False)
            assert_redirect_to(r, "access_denied", f"Student on {blocked}")
        api_r = stu.get("api/api-test-db-tools.php?action=status", allow_redirects=False)
        assert api_r.status == 403, f"Expected 403 for student on DB API, got {api_r.status}"
        return "Student allowed 4 student pages; blocked from Admin/Invigilator pages (access_denied) & API (403)"

    runner.check("auth", "Unauthenticated Redirect & 401 API Guard", test_unauthenticated_guards)
    runner.check("auth", "Invalid Login Rejection", test_invalid_login)
    runner.check("auth", "Admin Role Access", test_admin_access)
    runner.check("auth", "Invigilator RBAC Boundaries", test_invigilator_rbac)
    runner.check("auth", "Student RBAC Boundaries", test_student_rbac)


# ---------------------------------------------------------------------------
# Suite 2: HTTP CRUD, Scheduling & Operational APIs
# ---------------------------------------------------------------------------
def run_api_suite(runner: SuiteRunner) -> None:
    admin = runner.new_logged_in_client(*ADMIN_CREDS)

    def test_course_crud():
        r_add = admin.post_form("add-course.php", {"course_code": "ZHTTP901", "course_name": "HTTP Automated Test"}, allow_redirects=False)
        assert_redirect_to(r_add, "course-management.php?status=added", "Add course")

        r_dup = admin.post_form("add-course.php", {"course_code": "ZHTTP901", "course_name": "Duplicate"}, allow_redirects=True)
        assert "already exists" in r_dup.text, "Duplicate course code did not show error message"

        r_edit = admin.post_form("edit-course.php?id=ZHTTP901", {"course_name": "HTTP Automated Updated"}, allow_redirects=False)
        assert_redirect_to(r_edit, "course-management.php?status=updated", "Edit course")

        r_list = admin.get("course-management.php")
        assert "HTTP Automated Updated" in r_list.text, "Updated course name missing in course-management.php"

        r_del = admin.post_form("course-management.php", {"delete_course": "1", "course_code": "ZHTTP901"}, allow_redirects=True)
        assert "deleted successfully" in r_del.text, "Course delete confirmation missing"
        return "Course add, duplicate rejection, edit, list & safe delete passed"

    def test_hall_schedule_apis():
        # Save a temporary test hall via API
        r_hall = admin.post_json("api/api-save-hall.php", {
            "hall_id": 0,
            "location": "ZAPI Test Hall",
            "capacity": 6,
            "layout_rows": 2,
            "layout_cols": 3,
        })
        assert r_hall.json().get("status") == "success", f"api/api-save-hall failed: {r_hall.text}"

        # Query available halls for a future date
        r_halls = admin.post_json("api/api-get-halls.php", {
            "date": "2099-12-20",
            "start_time": "09:00:00",
            "end_time": "11:00:00",
            "students": 1,
            "session_id": 0,
        })
        h_json = r_halls.json()
        assert h_json.get("status") == "success" and len(h_json.get("halls", [])) > 0, f"api/api-get-halls empty: {r_halls.text}"
        z_hall = next((h for h in h_json["halls"] if h["location"] == "ZAPI Test Hall"), None)
        assert z_hall is not None, "Newly saved hall not returned by api/api-get-halls.php"

        # Find an existing course with enrolled students from course-management page or offering
        cm_html = admin.get("course-management.php").text
        codes = re.findall(r'<td class="course-code[^"]*">\s*([A-Za-z0-9_-]+)\s*</td>', cm_html)
        assert codes, "No courses found in course-management.php"

        picked_course = None
        picked_students = []
        for code in codes:
            rc = admin.post_json("api/api-get-course-students.php", {"course_code": code})
            cj = rc.json()
            if cj.get("status") == "success" and len(cj.get("students", [])) > 0:
                picked_course = code
                picked_students = cj["students"]
                break
        assert picked_course is not None, "No course with enrolled students found to test scheduling"

        r_inv = admin.post_json("api/api-get-invigilators.php", {
            "date": "2099-12-20",
            "start_time": "09:00:00",
            "end_time": "11:00:00",
            "hall_id": z_hall["exam_hall_id"],
            "session_id": 0,
        })
        inv_json = r_inv.json()
        assert inv_json.get("status") == "success" and len(inv_json.get("invigilators", [])) > 0, f"No invigilators returned: {r_inv.text}"

        # Create real exam schedule via api/api-save-schedule.php
        first_stu = picked_students[0]
        first_inv = inv_json["invigilators"][0]
        r_sched = admin.post_json("api/api-save-schedule.php", {
            "session_id": 0,
            "course_code": picked_course,
            "exam_date": "2099-12-20",
            "start_time": "09:00:00",
            "end_time": "11:00:00",
            "exam_hall_id": z_hall["exam_hall_id"],
            "hall_capacity": 6,
            "hall_rows": 2,
            "hall_cols": 3,
            "invigilators": [{"invigilator_id": first_inv["invigilator_id"], "role": "Chief Invigilator"}],
            "allocations": [{"matric_id": first_stu["matric_id"], "seat_number": "A1", "grid_row": 1, "grid_col": 1}],
        })
        assert r_sched.json().get("status") == "success", f"api-save-schedule failed: {r_sched.text}"
        return f"Created ZAPI Test Hall + scheduled {picked_course} for {first_stu['matric_id']} at A1"

    def test_operational_json_apis():
        sync = admin.get("api/api-exam-status-sync.php").json()
        assert isinstance(sync, dict) and len(sync) > 0, "api/api-exam-status-sync returned empty map"
        sid = int(next(iter(sync.keys())))

        r_auto = admin.post_form("api/api-update-automation.php", {
            "session_id": sid,
            "is_auto_start": 1,
            "auto_start_time": "08:55:00",
            "is_auto_end": 1,
            "auto_end_time": "11:05:00",
        })
        assert r_auto.json().get("success") is True, f"api-update-automation failed: {r_auto.text}"

        r_tog = admin.post_form("api/api-toggle-autostart.php", {"session_id": sid, "is_auto_start": 0})
        assert r_tog.json().get("success") is True, f"api-toggle-autostart failed: {r_tog.text}"

        stats = admin.get("api/api-dashboard-stats.php").json()
        assert stats.get("status") == "success" and "total_students" in stats.get("data", {}), f"Invalid stats: {stats}"

        cam = admin.get("api/api-check-camera.php").json()
        assert cam.get("status") == "success" and isinstance(cam.get("data"), dict), f"Invalid camera status: {cam}"

        for ep in ("api/api-active-exams.php", "api/api-security-alerts.php", "api/api-recognition-events.php", "api/api-notifications-live.php"):
            r = admin.get(ep)
            assert r.status == 200, f"{ep} HTTP {r.status}"
            r.json()  # Ensure valid JSON without PHP warnings

        r_sl = admin.get(f"api/api-short-leave.php?session_id={sid}")
        assert r_sl.status == 200, f"api/api-short-leave GET HTTP {r_sl.status}"
        r_sl.json()

        r_trig = admin.post_json("api/api-trigger-notification.php", {
            "user_id": 1,
            "type": "Automated Test",
            "message": "CLI integration notification probe",
        })
        assert r_trig.status in (200, 201) and r_trig.json().get("status") == "success", f"Trigger notification failed: {r_trig.text}"

        # Regression test: activate 2 sessions & verify api-active-exams (collation + dual active) & api-session-live-state
        all_sids = [int(k) for k in sync.keys()]
        active_test_sids = all_sids[:2] if len(all_sids) >= 2 else all_sids[:1]
        for test_sid in active_test_sids:
            admin.post_form("update-session.php", {"session_id": test_sid, "action": "resume"}, allow_redirects=False)

        r_act = admin.get("api/api-active-exams.php")
        assert r_act.status == 200, f"api/api-active-exams HTTP {r_act.status}"
        act_json = r_act.json()
        assert act_json.get("status") == "success", f"api/api-active-exams failed with active session: {r_act.text}"
        exams_data = act_json.get("data", [])
        returned_sids = {int(e["session_id"]) for e in exams_data}
        assert set(active_test_sids).issubset(returned_sids), f"Missing resumed sessions {active_test_sids} in {returned_sids}"
        assert all(isinstance(e.get("events"), list) and isinstance(e.get("security_alerts"), list) for e in exams_data), (
            "Active exam payload missing 'events' or 'security_alerts' list"
        )

        r_ls1 = admin.get(f"api/api-session-live-state.php?id={sid}")
        assert r_ls1.status == 200, f"api/api-session-live-state HTTP {r_ls1.status}"
        ls1 = r_ls1.json()
        assert ls1.get("status") == "success" and ls1.get("changed") is True and ls1.get("hash"), f"Unexpected live state: {ls1}"
        r_ls2 = admin.get(f"api/api-session-live-state.php?id={sid}&hash={urllib.parse.quote(ls1['hash'])}")
        ls2 = r_ls2.json()
        assert ls2.get("status") == "success" and ls2.get("changed") is False, f"Hash short-circuit failed: {ls2}"

        return f"Verified automation, stats, active-monitor collation/dual-session ({active_test_sids}) & live-state hash"

    def test_course_offering_form():
        admin.post_form("add-course.php", {"course_code": "ZOFFER99", "course_name": "Offering FK Test"}, allow_redirects=False)
        html = admin.get("course-offering-management.php").text
        m = re.search(r'name="semester_id"\s+value="(\d+)"', html)
        assert m, "Could not locate semester_id in course-offering-management.php"
        sem_id = m.group(1)
        r_add_sec = admin.post_form("course-offering-management.php", {
            "action": "add_section",
            "semester_id": sem_id,
            "course_code": "ZOFFER99",
            "section_code": "99",
        }, allow_redirects=False)
        assert_redirect_to(r_add_sec, "course-offering-management.php", "Add offering section")
        after = admin.get(f"course-offering-management.php?sem_id={sem_id}").text
        assert "ZOFFER99" in after and "Section 99" in after, "Created offering section missing in UI"
        return f"Course offering section created & listed (semester #{sem_id}, ZOFFER99 Sec 99)"

    runner.check("api", "Course Management CRUD & Duplicate Rejection", test_course_crud)
    runner.check("api", "Exam Hall, Capacity, Overlap & Schedule APIs", test_hall_schedule_apis)
    runner.check("api", "Live Operations, Automation, Stats & Notification APIs", test_operational_json_apis)
    runner.check("api", "Course Offering Section Form Endpoint", test_course_offering_form)


# ---------------------------------------------------------------------------
# Suite 3: PDF Report Endpoints
# ---------------------------------------------------------------------------
def run_reports_suite(runner: SuiteRunner) -> None:
    admin = runner.new_logged_in_client(*ADMIN_CREDS)
    sync = admin.get("api/api-exam-status-sync.php").json()
    ended_ids = [int(k) for k, v in sync.items() if str(v).lower() == "ended"]
    any_ids = [int(k) for k in sync.keys()]
    target_sid = ended_ids[0] if ended_ids else (any_ids[0] if any_ids else 0)

    def test_admin_single_report():
        assert target_sid > 0, "No exam session available for report generation"
        r = admin.get(f"generate-report.php?session_id={target_sid}&view=1", timeout=35)
        assert r.status == 200, f"generate-report HTTP {r.status}"
        assert r.body.startswith(b"%PDF-"), f"Expected %PDF- header, got {r.body[:60]!r}"
        return f"Admin single-session PDF valid for session #{target_sid} ({round(len(r.body)/1024, 1)} KB)"

    def test_invigilator_report_access():
        inv = runner.new_logged_in_client(*INVIG_CREDS)
        r_page = inv.get("report.php")
        assert r_page.status == 200, f"Invigilator report.php HTTP {r_page.status}"
        m = re.search(r'generate-report\.php\?session_id=(\d+)', r_page.text) or re.search(r'value="(\d+)"[^>]*>', r_page.text)
        if not m:
            r_sess = inv.get("exam-session-management.php").text
            m = re.search(r'view-exam-session\.php\?id=(\d+)', r_sess)
        if not m:
            return "Invigilator report.php accessible (no assigned ended session present)"
        inv_sid = int(m.group(1))
        r_pdf = inv.get(f"generate-report.php?session_id={inv_sid}&view=1", timeout=35)
        assert r_pdf.status == 200 and r_pdf.body.startswith(b"%PDF-"), f"Invigilator PDF failed for session #{inv_sid}"
        return f"Invigilator report PDF valid for assigned session #{inv_sid} ({round(len(r_pdf.body)/1024, 1)} KB)"

    def test_process_report_unified():
        assert target_sid > 0, "No exam session available for process-report"
        cm_html = admin.get("course-management.php").text
        courses = re.findall(r'<td class="course-code[^"]*">\s*([A-Za-z0-9_-]+)\s*</td>', cm_html)
        assert courses, "No courses available for unified course report"

        r_sess_pdf = admin.post_form("process-report.php", {
            "report_type": "session",
            "session_ids": str(target_sid),
        }, allow_redirects=True, timeout=35)
        assert r_sess_pdf.status == 200 and r_sess_pdf.body.startswith(b"%PDF-"), (
            f"process-report session PDF invalid (HTTP {r_sess_pdf.status}, head={r_sess_pdf.body[:80]!r})"
        )

        r_course_pdf = admin.post_form("process-report.php", {
            "report_type": "course",
            "course_codes": courses[0],
        }, allow_redirects=True, timeout=35)
        assert r_course_pdf.status == 200 and r_course_pdf.body.startswith(b"%PDF-"), (
            f"process-report course PDF invalid (HTTP {r_course_pdf.status}, head={r_course_pdf.body[:80]!r})"
        )
        return (
            f"Session PDF ({round(len(r_sess_pdf.body)/1024, 1)} KB) & Course '{courses[0]}' PDF "
            f"({round(len(r_course_pdf.body)/1024, 1)} KB) generated cleanly"
        )

    def test_internal_daemon_hmac_report():
        assert target_sid > 0, "No exam session available for HMAC report check"
        anon = SessionClient(runner.base_url)
        r_no_key = anon.get(f"api/api-generate-report.php?session_id={target_sid}", allow_redirects=False)
        assert r_no_key.status in (301, 302, 303) and "index.php" in r_no_key.location, (
            f"Unauthenticated report call must redirect to index.php, got {r_no_key.status} {r_no_key.location}"
        )
        r_bad_key = anon.request("GET", f"api/api-generate-report.php?session_id={target_sid}", headers={"X-PSM-Internal-Key": "invalid"}, allow_redirects=False)
        assert r_bad_key.status in (301, 302, 303) and "index.php" in r_bad_key.location, "Invalid HMAC key was not rejected"

        valid_sig = hmac.new(b"psm", f"generate_report:{target_sid}".encode("utf-8"), hashlib.sha256).hexdigest()
        r_ok = anon.request(
            "GET",
            f"api/api-generate-report.php?session_id={target_sid}",
            headers={"X-PSM-Internal-Key": valid_sig},
            allow_redirects=False,
            timeout=35,
        )
        assert r_ok.status == 200 and r_ok.json().get("status") == "success", f"Internal daemon HMAC report failed: {r_ok.text}"
        return f"Verified HMAC daemon report auth (rejected anon/invalid; valid generated PDF for session #{target_sid})"

    runner.check("reports", "Admin Unified Single-Session PDF", test_admin_single_report)
    runner.check("reports", "Invigilator Unified PDF Access", test_invigilator_report_access)
    runner.check("reports", "Unified Multi/Course Report (process-report.php)", test_process_report_unified)
    runner.check("reports", "Internal Auto-End Daemon HMAC Report Auth", test_internal_daemon_hmac_report)


# ---------------------------------------------------------------------------
# Suite 4: Built-In PHP Diagnostics Self-Test
# ---------------------------------------------------------------------------
def run_php_diagnostics_suite(runner: SuiteRunner) -> None:
    admin = runner.new_logged_in_client(*ADMIN_CREDS)

    def test_php_diag():
        resp = db_tool_call(admin, "run_diagnostics")
        data = resp["data"]
        s = data["summary"]
        failed = [r for r in data["results"] if not r["passed"]]
        assert s["failed"] == 0, "PHP diagnostics failures: " + "; ".join(f"{f['name']}: {f['detail']}" for f in failed)
        return f"{s['passed']}/{s['total']} server-side checks passed + rolled back"

    runner.check("diagnostics", "Server-Side Internal Diagnostics Suite", test_php_diag)


# ---------------------------------------------------------------------------
# Suite 5: Headless Chromium UI & JS Zero-Error Verification
# ---------------------------------------------------------------------------
async def _run_ui_async(runner: SuiteRunner) -> None:
    async with CdpSession() as cdp:
        async def visit_pages_clean(role_label: str, creds: Tuple[str, str], pages: List[str]) -> str:
            landed = await cdp.login(runner.base_url, *creds)
            assert "homepage.php" in landed, f"{role_label} Chromium login landed on {landed}"
            checked = 0
            for p in pages:
                info = await cdp.goto(f"{runner.base_url}/{p}")
                assert "index.php" not in info["url"], f"{role_label} redirected to login on {p}"
                assert "access_denied" not in info["url"], f"{role_label} got access_denied on {p}"
                assert not info["exceptions"], f"{role_label} JS exception on {p}: {info['exceptions']}"
                assert not info["console_errors"], f"{role_label} console error on {p}: {info['console_errors']}"
                assert not info["http_errors"], f"{role_label} HTTP error on {p}: {info['http_errors']}"
                checked += 1
            return f"{role_label}: {checked} pages loaded with 0 JS/console/HTTP errors"

        # Admin UI pass + interactive checks
        def check_sync(coro):
            return asyncio.get_running_loop()

        # Run inside current event loop cleanly via helpers
        t0 = time.perf_counter()
        try:
            detail = await visit_pages_clean("Admin", ADMIN_CREDS, [
                "homepage.php",
                "dashboard.php",
                "exam-scheduling.php",
                "exam-session-management.php",
                "course-management.php",
                "course-offering-management.php",
                "student-management.php",
                "attendance-logging.php",
                "camera-management.php",
                "report.php",
                "test-suite.php",
            ])

            # Interactive Check 1: Search bar on course-management.php filters live
            await cdp.goto(f"{runner.base_url}/course-management.php", wait_ms=500)
            filter_ok = await cdp.eval_js(
                """(() => {
                    const inp = document.getElementById('searchInput');
                    const rows = document.querySelectorAll('#courseTable tbody tr');
                    if (!inp || !rows.length) return true;
                    inp.value = '___NON_EXISTENT_COURSE___';
                    inp.dispatchEvent(new Event('input', { bubbles: true }));
                    const vis = Array.from(rows).filter(r => r.style.display !== 'none').length;
                    return vis === 0;
                })()"""
            )
            assert filter_ok, "course-management.php live search bar did not filter non-matching rows"

            # Interactive Check 2: Activate sessions & verify dashboard.php Live Exam Monitor + Feed + view-exam-session.php tabs
            api_admin = runner.new_logged_in_client(*ADMIN_CREDS)
            sess_map = api_admin.get("api/api-exam-status-sync.php").json()
            live_sids = [int(k) for k in list(sess_map.keys())[:2]]
            for lsid in live_sids:
                api_admin.post_form("update-session.php", {"session_id": lsid, "action": "resume"}, allow_redirects=False)

            dash_info = await cdp.goto(f"{runner.base_url}/dashboard.php", wait_ms=900)
            assert not dash_info["exceptions"], f"dashboard.php active-session JS exception: {dash_info['exceptions']}"
            assert not dash_info["console_errors"], f"dashboard.php active-session console error: {dash_info['console_errors']}"
            dash_live = await cdp.eval_js(
                """(() => {
                    const cards = document.querySelectorAll('#active-exam-container .status-pill');
                    const activeHtml = (document.getElementById('active-exam-container') || {}).innerText || '';
                    const feedHtml = (document.getElementById('global-feed-container') || {}).innerText || '';
                    const statActive = parseInt((document.getElementById('stat-active') || {}).innerText || '0', 10);
                    return {
                        cardCount: cards.length,
                        statActive: statActive,
                        hasNoActiveText: activeHtml.includes('No exams are currently active.'),
                        hasFeedContent: feedHtml.trim().length > 0
                    };
                })()"""
            )
            assert dash_live["cardCount"] >= len(live_sids) and dash_live["statActive"] >= len(live_sids) and not dash_live["hasNoActiveText"], (
                f"Dashboard Live Exam Monitor blank while active: {dash_live}"
            )
            assert dash_live["hasFeedContent"], "Dashboard System Event Feed empty while active"

            for lsid in live_sids:
                s_info = await cdp.goto(f"{runner.base_url}/view-exam-session.php?id={lsid}", wait_ms=800)
                assert not s_info["exceptions"], f"view-exam-session({lsid}) JS exception: {s_info['exceptions']}"
                assert not s_info["console_errors"], f"view-exam-session({lsid}) console error: {s_info['console_errors']}"
                tabs_clicked = await cdp.eval_js(
                    """(() => {
                        const btns = Array.from(document.querySelectorAll('.tab-btn, [data-tab], .psm-tab, .pill-btn'));
                        btns.forEach(b => b.click());
                        return btns.length;
                    })()"""
                )
                await asyncio.sleep(0.3)
                assert not cdp._exceptions, f"JS exception clicking view-exam-session({lsid}) tabs ({tabs_clicked}): {cdp._exceptions}"

            # Interactive Check 3: test-suite.php UI populates DB table inventory & runs diagnostics interactively
            await cdp.goto(f"{runner.base_url}/test-suite.php", wait_ms=900)
            ui_ok = await cdp.eval_js(
                """(() => {
                    const inv = document.querySelectorAll('#inventoryTableBody tr');
                    const btn = document.getElementById('btnRunAllTests');
                    return inv.length >= 18 && !!btn;
                })()"""
            )
            assert ui_ok, "test-suite.php inventory or run button did not render"

            await cdp.eval_js("document.getElementById('btnRunAllTests').click()")
            final_score = ""
            for _ in range(45):
                await asyncio.sleep(0.5)
                score = await cdp.eval_js("document.getElementById('kpiTestScore')?.textContent || ''")
                if "/" in str(score):
                    final_score = str(score)
                    break
            assert final_score and not final_score.startswith("0 /"), f"test-suite.php UI run failed: score='{final_score}'"
            assert not cdp._exceptions, f"JS exception on test-suite.php UI run: {cdp._exceptions}"

            ms = round((time.perf_counter() - t0) * 1000, 1)
            msg = f"{detail}; search/tabs/test-suite UI interactive score={final_score}"
            runner.results.append(CaseResult("ui", "Admin Chromium E2E & Test Console UI", True, ms, msg))
            print(f"  [PASS] [ui] Admin Chromium E2E & Test Console UI: {msg} ({ms}ms)")
        except Exception as exc:
            ms = round((time.perf_counter() - t0) * 1000, 1)
            runner.results.append(CaseResult("ui", "Admin Chromium E2E & Test Console UI", False, ms, str(exc)))
            print(f"  [FAIL] [ui] Admin Chromium E2E & Test Console UI: {exc} ({ms}ms)")

    # Fresh browser context per non-admin role to ensure clean session cookies
    for role_name, creds, pages in [
        ("Invigilator", INVIG_CREDS, ["homepage.php", "dashboard.php", "exam-session-management.php", "invigilator-camera-status.php", "attendance-logging-invigilator.php", "report.php"]),
        ("Student", STUDENT_CREDS, ["homepage.php", "exam-timetable-student.php", "attendance-history.php", "register-course.php", "face-registration-student.php"]),
    ]:
        t0 = time.perf_counter()
        try:
            async with CdpSession() as role_cdp:
                landed = await role_cdp.login(runner.base_url, *creds)
                assert "homepage.php" in landed, f"{role_name} Chromium login failed ({landed})"
                for p in pages:
                    info = await role_cdp.goto(f"{runner.base_url}/{p}")
                    assert "index.php" not in info["url"], f"{role_name} kicked to login on {p}"
                    assert "access_denied" not in info["url"], f"{role_name} denied {p}"
                    assert not info["exceptions"], f"{role_name} JS exception on {p}: {info['exceptions']}"
                    assert not info["console_errors"], f"{role_name} console error on {p}: {info['console_errors']}"
                    assert not info["http_errors"], f"{role_name} HTTP error on {p}: {info['http_errors']}"

                if role_name == "Student":
                    # Check preparation modal Cancel button & sidebar avatar
                    await role_cdp.goto(f"{runner.base_url}/face-registration-student.php", wait_ms=600)
                    avatar_ok = await role_cdp.eval_js("!!document.querySelector('.psm-sidebar-user__avatar')")
                    assert avatar_ok, "Sidebar user avatar missing"

            ms = round((time.perf_counter() - t0) * 1000, 1)
            msg = f"{role_name}: all {len(pages)} pages verified in Chromium with 0 errors"
            runner.results.append(CaseResult("ui", f"{role_name} Chromium UI Smoke Pass", True, ms, msg))
            print(f"  [PASS] [ui] {role_name} Chromium UI Smoke Pass: {msg} ({ms}ms)")
        except Exception as exc:
            ms = round((time.perf_counter() - t0) * 1000, 1)
            runner.results.append(CaseResult("ui", f"{role_name} Chromium UI Smoke Pass", False, ms, str(exc)))
            print(f"  [FAIL] [ui] {role_name} Chromium UI Smoke Pass: {exc} ({ms}ms)")


def run_ui_suite(runner: SuiteRunner) -> None:
    asyncio.run(_run_ui_async(runner))


# ---------------------------------------------------------------------------
# Suite 6: Python AI Service & Syntax Integrity
# ---------------------------------------------------------------------------
def run_ai_suite(runner: SuiteRunner) -> None:
    def test_python_syntax():
        files = sorted(glob.glob(os.path.join(REPO_ROOT, "python", "*.py")) + glob.glob(os.path.join(REPO_ROOT, "tests", "*.py")))
        with tempfile.TemporaryDirectory() as tmpdir:
            for idx, f in enumerate(files):
                py_compile.compile(f, cfile=os.path.join(tmpdir, f"mod_{idx}.pyc"), doraise=True)
        return f"Compiled {len(files)} Python file(s) with zero syntax errors"

    def test_fastapi_endpoints():
        cli = SessionClient(runner.ai_url, timeout=5)
        r = cli.get("openapi.json")
        assert r.status == 200, f"AI OpenAPI endpoint HTTP {r.status}"
        spec = r.json()
        paths = set(spec.get("paths", {}).keys())
        expected = {"/register-reference", "/register-face"}
        missing = expected - paths
        assert not missing, f"Missing AI endpoints in FastAPI spec: {missing}"
        return f"FastAPI online ({len(paths)} routes advertised, including {', '.join(sorted(expected))})"

    def test_camera_preview_port():
        host = urllib.parse.urlparse(runner.base_url).hostname or "172.22.0.1"
        with socket.create_connection((host, DEFAULT_CAM_PORT), timeout=3):
            pass
        return f"Camera preview service TCP {host}:{DEFAULT_CAM_PORT} open"

    runner.check("ai", "Python Syntax Compilation Check", test_python_syntax)
    runner.check("ai", "FastAPI AI Service & Routes Check", test_fastapi_endpoints)
    runner.check("ai", "Camera Preview Port Reachability", test_camera_preview_port)


# ---------------------------------------------------------------------------
# CLI Main Entrypoint & Snapshot/Reset Orchestration
# ---------------------------------------------------------------------------
def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description="PSM Automated Test Suite & Database Reset Tool")
    parser.add_argument("--base-url", default=DEFAULT_BASE_URL, help="Web application base URL")
    parser.add_argument("--ai-url", default=DEFAULT_AI_URL, help="Python FastAPI base URL")
    parser.add_argument("--suite", default="all", help="Comma-separated suites: all,auth,api,reports,diagnostics,ui,ai")
    parser.add_argument("--snapshot", metavar="NAME", help="Save a DB snapshot with given name and exit")
    parser.add_argument("--reset", action="store_true", help="Restore saved DB snapshot (--snapshot-name) and exit")
    parser.add_argument("--snapshot-name", default="baseline", help="Snapshot name for --reset (default: baseline)")
    parser.add_argument("--reset-transient", action="store_true", help="Clear notifications, alerts, short_leave, reports & temp files and exit")
    parser.add_argument("--reset-exam-activity", action="store_true", help="Clear all exam activity & runtime tables while preserving master data and exit")
    parser.add_argument("--no-reset", action="store_true", help="Do NOT automatically restore DB after running tests (debug only)")
    return parser.parse_args()


def main() -> int:
    args = parse_args()
    runner = SuiteRunner(args.base_url, args.ai_url)

    # Utility reset / snapshot commands (single-action mode)
    if args.snapshot:
        admin = runner.new_logged_in_client(*ADMIN_CREDS)
        res = db_tool_call(admin, "create_snapshot", {"name": args.snapshot, "overwrite": True})
        print("SUCCESS:", res["message"])
        return 0

    if args.reset:
        admin = runner.new_logged_in_client(*ADMIN_CREDS)
        res = db_tool_call(admin, "restore_snapshot", {"name": args.snapshot_name, "clean_new_files": True})
        print("SUCCESS:", res["message"])
        return 0

    if args.reset_transient:
        admin = runner.new_logged_in_client(*ADMIN_CREDS)
        res = db_tool_call(admin, "reset_transient", {})
        print("SUCCESS:", res["message"])
        return 0

    if args.reset_exam_activity:
        admin = runner.new_logged_in_client(*ADMIN_CREDS)
        res = db_tool_call(admin, "reset_exam_activity", {})
        print("SUCCESS:", res["message"])
        return 0

    all_order = ["auth", "api", "reports", "diagnostics", "ui", "ai"]
    if args.suite.strip().lower() == "all":
        selected = all_order
    else:
        selected = [s.strip().lower() for s in args.suite.split(",") if s.strip()]
        invalid = set(selected) - set(all_order)
        if invalid:
            print(f"Unknown suite(s): {', '.join(sorted(invalid))}. Valid: {', '.join(all_order)}", file=sys.stderr)
            return 2

    mutating = any(s in ("api", "reports", "diagnostics", "ui") for s in selected)
    auto_snap = "auto_cli_pretest"
    pre_counts: Dict[str, int] = {}

    admin_ctrl = runner.new_logged_in_client(*ADMIN_CREDS)
    if mutating and not args.no_reset:
        pre_status = db_tool_call(admin_ctrl, "status", method="GET")
        pre_counts = {t: m["row_count"] for t, m in pre_status["data"]["tables"].items()}
        snap_res = db_tool_call(admin_ctrl, "create_snapshot", {"name": auto_snap, "overwrite": True})
        print(f"[Setup] Saved pre-test safety snapshot '{auto_snap}' ({snap_res['data']['total_rows']} rows)")

    print(f"\nRunning PSM Automated Test Suite ({', '.join(selected)}) against {runner.base_url} ...\n")

    try:
        if "auth" in selected:
            run_auth_suite(runner)
        if "api" in selected:
            run_api_suite(runner)
        if "reports" in selected:
            run_reports_suite(runner)
        if "diagnostics" in selected:
            run_php_diagnostics_suite(runner)
        if "ui" in selected:
            run_ui_suite(runner)
        if "ai" in selected:
            run_ai_suite(runner)
    finally:
        if mutating and not args.no_reset:
            print(f"\n[Teardown] Restoring database snapshot '{auto_snap}' and cleaning test files...")
            try:
                admin_ctrl = runner.new_logged_in_client(*ADMIN_CREDS)
                restore_res = db_tool_call(admin_ctrl, "restore_snapshot", {"name": auto_snap, "clean_new_files": True})
                db_tool_call(admin_ctrl, "delete_snapshot", {"name": auto_snap})
                post_status = db_tool_call(admin_ctrl, "status", method="GET")
                post_counts = {t: m["row_count"] for t, m in post_status["data"]["tables"].items()}
                runner.check(
                    "rollback",
                    "Post-Suite Exact Database Row Parity",
                    lambda: (
                        (_ for _ in ()).throw(AssertionError(f"Row mismatch: pre={pre_counts} post={post_counts}"))
                        if pre_counts != post_counts
                        else f"All {len(post_counts)} tables restored cleanly; removed {restore_res['data']['cleaned_files']} file(s)"
                    ),
                )
            except Exception as exc:
                print(f"  [FAIL] [rollback] Snapshot restore failed: {exc}")
                runner.results.append(CaseResult("rollback", "Post-Suite Exact Database Row Parity", False, 0.0, str(exc)))

    passed = sum(1 for r in runner.results if r.passed)
    failed = len(runner.results) - passed
    print(f"\n=== Summary: {passed}/{len(runner.results)} Passed, {failed} Failed ===")
    return 0 if failed == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
