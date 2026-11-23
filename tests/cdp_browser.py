"""Async Headless Chromium CDP helper for automated UI & DOM verification."""

import asyncio
import json
import os
import shutil
import socket
import subprocess
import tempfile
import urllib.request
from typing import Any, Dict, List, Optional

import aiohttp


def _free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(("127.0.0.1", 0))
        return int(s.getsockname()[1])


class CdpSession:
    """Manages an isolated headless Chromium process and single page CDP connection."""

    def __init__(self, chromium_bin: str = "/usr/bin/chromium"):
        self.chromium_bin = chromium_bin
        self.user_data_dir: Optional[str] = None
        self.proc: Optional[subprocess.Popen] = None
        self.port: int = 0
        self.http_session: Optional[aiohttp.ClientSession] = None
        self.ws: Optional[aiohttp.ClientWebSocketResponse] = None
        self._cmd_id = 0
        self._pending: Dict[int, asyncio.Future] = {}
        self._events: List[Dict[str, Any]] = []
        self._reader_task: Optional[asyncio.Task] = None
        self._console_errors: List[str] = []
        self._exceptions: List[str] = []
        self._http_errors: List[str] = []
        self._base_origin: str = ""

    async def __aenter__(self) -> "CdpSession":
        await self.start()
        return self

    async def __aexit__(self, exc_type, exc, tb) -> None:
        await self.close()

    async def start(self) -> None:
        if not os.path.exists(self.chromium_bin):
            raise RuntimeError(f"Chromium binary not found at {self.chromium_bin}")
        self.port = _free_port()
        self.user_data_dir = tempfile.mkdtemp(prefix="psm_cdp_")
        cmd = [
            self.chromium_bin,
            "--headless=new",
            "--no-sandbox",
            "--disable-gpu",
            "--disable-dev-shm-usage",
            f"--remote-debugging-port={self.port}",
            f"--user-data-dir={self.user_data_dir}",
            "--window-size=1440,900",
            "about:blank",
        ]
        self.proc = subprocess.Popen(
            cmd,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )

        # Wait for DevTools JSON endpoint
        ws_url = None
        for _ in range(50):
            await asyncio.sleep(0.15)
            try:
                with urllib.request.urlopen(f"http://127.0.0.1:{self.port}/json/list", timeout=2) as r:
                    targets = json.loads(r.read().decode())
                for t in targets:
                    if t.get("type") == "page" and t.get("webSocketDebuggerUrl"):
                        ws_url = t["webSocketDebuggerUrl"]
                        break
                if ws_url:
                    break
            except Exception:
                continue

        if not ws_url:
            await self.close()
            raise RuntimeError("Headless Chromium failed to expose CDP WebSocket endpoint")

        self.http_session = aiohttp.ClientSession()
        self.ws = await self.http_session.ws_connect(ws_url, max_msg_size=16 * 1024 * 1024)
        self._reader_task = asyncio.create_task(self._read_loop())

        await self.send("Page.enable")
        await self.send("Runtime.enable")
        await self.send("Network.enable")

    async def _read_loop(self) -> None:
        assert self.ws is not None
        try:
            async for msg in self.ws:
                if msg.type != aiohttp.WSMsgType.TEXT:
                    continue
                data = json.loads(msg.data)
                if "id" in data:
                    fut = self._pending.pop(data["id"], None)
                    if fut and not fut.done():
                        if "error" in data:
                            fut.set_exception(RuntimeError(str(data["error"])))
                        else:
                            fut.set_result(data.get("result", {}))
                else:
                    method = data.get("method", "")
                    params = data.get("params", {})
                    if method == "Runtime.exceptionThrown":
                        exc = params.get("exceptionDetails", {})
                        desc = exc.get("exception", {}).get("description") or exc.get("text", "Uncaught JS exception")
                        self._exceptions.append(str(desc))
                    elif method == "Runtime.consoleAPICalled":
                        if params.get("type") == "error":
                            args = [str(a.get("value", a.get("description", ""))) for a in params.get("args", [])]
                            text = " ".join(args)
                            # Ignore expected offline camera/external font console warnings unless same-origin
                            if not ("fonts.googleapis" in text or "fonts.gstatic" in text):
                                self._console_errors.append(text)
                    elif method == "Network.responseReceived":
                        resp = params.get("response", {})
                        url = resp.get("url", "")
                        status = int(resp.get("status", 0))
                        if self._base_origin and url.startswith(self._base_origin) and status >= 400:
                            self._http_errors.append(f"HTTP {status} on {url}")
        except asyncio.CancelledError:
            pass

    async def send(self, method: str, params: Optional[Dict[str, Any]] = None) -> Dict[str, Any]:
        assert self.ws is not None
        self._cmd_id += 1
        cid = self._cmd_id
        fut = asyncio.get_running_loop().create_future()
        self._pending[cid] = fut
        await self.ws.send_json({"id": cid, "method": method, "params": params or {}})
        return await asyncio.wait_for(fut, timeout=15)

    def clear_errors(self) -> None:
        self._console_errors.clear()
        self._exceptions.clear()
        self._http_errors.clear()

    async def eval_js(self, expression: str) -> Any:
        res = await self.send(
            "Runtime.evaluate",
            {
                "expression": expression,
                "returnByValue": True,
                "awaitPromise": True,
            },
        )
        if "exceptionDetails" in res:
            desc = res["exceptionDetails"].get("exception", {}).get("description") or str(res["exceptionDetails"])
            raise RuntimeError(f"JS evaluation error: {desc}")
        return res.get("result", {}).get("value")

    async def goto(self, url: str, wait_ms: int = 800) -> Dict[str, Any]:
        if url.startswith("http"):
            parts = url.split("/", 3)
            self._base_origin = "/".join(parts[:3])
        self.clear_errors()
        await self.send("Page.navigate", {"url": url})
        await asyncio.sleep(wait_ms / 1000.0)
        # Wait until document.readyState === 'complete'
        for _ in range(30):
            state = await self.eval_js("document.readyState")
            if state == "complete":
                break
            await asyncio.sleep(0.1)
        await asyncio.sleep(0.25)
        current_url = await self.eval_js("window.location.href")
        title = await self.eval_js("document.title")
        return {
            "url": current_url,
            "title": title,
            "exceptions": list(self._exceptions),
            "console_errors": list(self._console_errors),
            "http_errors": list(self._http_errors),
        }

    async def login(self, base_url: str, email: str, password: str) -> str:
        await self.goto(f"{base_url.rstrip('/')}/index.php", wait_ms=500)
        await self.eval_js(
            f"""(() => {{
                const e = document.querySelector('input[name="email"]');
                const p = document.querySelector('input[name="password"]');
                const f = e && e.closest('form');
                if (!e || !p || !f) throw new Error('Login form missing on index.php');
                e.value = {json.dumps(email)};
                p.value = {json.dumps(password)};
                f.submit();
            }})()"""
        )
        for _ in range(35):
            await asyncio.sleep(0.15)
            cur = await self.eval_js("window.location.href")
            if cur and "homepage.php" in cur:
                break
        await asyncio.sleep(0.3)
        return str(await self.eval_js("window.location.href"))

    async def close(self) -> None:
        if self._reader_task:
            self._reader_task.cancel()
            try:
                await self._reader_task
            except Exception:
                pass
            self._reader_task = None
        if self.ws:
            try:
                await self.ws.close()
            except Exception:
                pass
            self.ws = None
        if self.http_session:
            try:
                await self.http_session.close()
            except Exception:
                pass
            self.http_session = None
        if self.proc:
            try:
                self.proc.terminate()
                self.proc.wait(timeout=3)
            except Exception:
                try:
                    self.proc.kill()
                except Exception:
                    pass
            self.proc = None
        if self.user_data_dir and os.path.exists(self.user_data_dir):
            shutil.rmtree(self.user_data_dir, ignore_errors=True)
            self.user_data_dir = None
