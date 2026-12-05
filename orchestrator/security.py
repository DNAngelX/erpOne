"""Release evidence on trusted, pinned manifests and text sources."""
from __future__ import annotations

import json
from pathlib import Path
import re
import subprocess

from .runner import SECRET

ACCEPTED={"MIT","ISC","BSD-2-Clause","BSD-3-Clause","Apache-2.0","0BSD","CC0-1.0","BlueOak-1.0.0","Unlicense","Python-2.0"}
BINARY={"png","jpg","jpeg","webp","woff2","ico"}


def audit(repo, online=False):
    repo=Path(repo).resolve()
    entries=subprocess.check_output(["git","-C",str(repo),"ls-files","-z","--cached","--others","--exclude-standard"],text=True).split("\0")
    suspects=[]
    for name in sorted(set(entries)-{""}):
        f=repo/name
        if f.is_symlink() or f.suffix in {".sql",".gz",".pem",".key",".dump"}:
            suspects.append(name)
            continue
        if not f.exists() or f.suffix.removeprefix(".") in BINARY:
            continue
        if not f.resolve().is_relative_to(repo) or f.stat().st_size>3_000_000:
            suspects.append(name)
            continue
        try:
            content=f.read_text()
        except UnicodeError:
            suspects.append(name)
            continue
        if SECRET.search(content):
            # Report filenames only. A maintainer can distinguish fixtures from real values.
            suspects.append(name)
    licenses=[]
    locks={name:json.loads((repo/name).read_text()) for name in ("composer.lock","package-lock.json") if (repo/name).is_file()}
    composer=locks.get("composer.lock",{})
    for package in composer.get("packages",[])+composer.get("packages-dev",[]):
        values=package.get("license",[])
        if not set(values)&ACCEPTED:
            licenses.append({"name":package["name"],"declared":values,"ecosystem":"composer"})
    for key,package in locks.get("package-lock.json",{}).get("packages",{}).items():
        if not key:
            continue
        license=package.get("license")
        if not license or not isinstance(license,str) or not any(x in ACCEPTED for x in re.findall(r"[\w.-]+",license)):
            licenses.append({"name":key,"declared":license,"ecosystem":"npm"})
    scans={}
    if online:
        for name,cmd in {"composer":["composer","audit","--locked","--format=json"],
                         "npm":["npm","audit","--audit-level=high","--json"]}.items():
            result=subprocess.run(cmd,cwd=repo,stdout=subprocess.PIPE,stderr=subprocess.DEVNULL,text=True,timeout=60)
            try:
                payload=json.loads(result.stdout)
                if name=="composer":
                    advisories=payload["advisories"]
                    if not isinstance(advisories,(dict,list)):
                        raise ValueError("Invalid Composer report.")
                    count=sum(len(items) for items in advisories.values()) if isinstance(advisories,dict) else len(advisories)
                else:
                    count=payload["metadata"]["vulnerabilities"]
                    if not isinstance(count,dict) or type(count.get("total")) is not int:
                        raise ValueError("Invalid npm report.")
                scans[name]={"exit_code":result.returncode,"counts":count}
            except (TypeError,ValueError,KeyError):
                scans[name]={"exit_code":result.returncode,"unavailable":True}
    return {"files_requiring_secret_or_pii_review":suspects,"license_review_required":licenses,"dependency_scans":scans,
            "release_ready":not suspects and not licenses and bool(scans) and all(
                r["exit_code"]==0 and not r.get("unavailable") for r in scans.values()),
            "limits":"Pattern screening is not proof of no personal data, no proprietary content, or acceptable legal licensing. Retain independent source review."}
