"""What the back office should show after `php artisan demo:fill`, worked out by hand rules.

Reads only apps/platform/database/demo/hardware-grocery.json and shares no code with the app,
so a difference is a finding. The rules are ADR 0002, 0028, 0033, 0034 and 0035. Never change
this to match the app: find out which one is wrong.

    python scripts/demo-expected.py            prints the figures
    python scripts/demo-expected.py --json F   writes them to F (the test's fixture)
"""
import json
import math
import sys
from collections import defaultdict
from fractions import Fraction as F
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
DATA = json.loads((ROOT / "apps/platform/database/demo/hardware-grocery.json").read_text(encoding="utf-8"))
NAMED = ["GRO-MEAL10", "GRO-OIL2", "PLB-TAP", "TLS-HAMMER", "TLS-LOCK"]


def half_up(x):
    """Half away from zero, once, to a whole minor unit."""
    x = F(x)
    return int(math.copysign(math.floor(abs(x) + F(1, 2)), x)) if x else 0


items = {}
for product in DATA["products"]:
    for v in product["variants"]:
        items[v["sku"]] = {**v, "name": f"{product['name']} {v['variant'] or ''}".strip(), "category": product["category"]}


def factor(sku, pack):
    return F(items[sku]["pack"]["factor"]) if pack else F(1)


def rate(currency, day):
    if currency == "USD":
        return F(1)
    return F([r["rate"] for r in DATA["rates"] if r["currency"] == currency and r["day"] <= day][-1])


# Weighted average cost: everything is received before the first sale.
on_hand, cost = defaultdict(F), {}
for receipt in DATA["receipts"]:
    for sku, pack, quantity, unit_cost in receipt["lines"]:
        units = F(quantity) * factor(sku, pack)
        value = half_up(half_up(F(quantity) * unit_cost) / F(receipt["rate"] or 1))
        cost[sku] = half_up((on_hand[sku] * cost.get(sku, 0) + value) / (on_hand[sku] + units))
        on_hand[sku] += units
for sku, quantity in DATA["opening"]["lines"]:
    on_hand[sku] += F(quantity)

fee_percent = {(f["method"], f["currency"]): F(f["percent"]) for f in DATA["fees"]}
sales_usd = refunds_usd = uncosted = uncosted_back = goods = fees = losses = F(0)
accounts, wallets = defaultdict(int), defaultdict(int)
shifts, counts, kept, flags = [], defaultdict(int), {}, []

for day in DATA["days"]:
    d = day["day"]
    drawer = defaultdict(int)
    for currency, note, n in day["float"]:
        drawer[currency] += note * n
    voided = {v["sale"] for v in day["voids"]}
    for sale in day["sales"]:
        counts["sales made"] += 1
        key = sale.get("key")
        if key in voided:
            counts["voids"] += 1
            continue
        r = rate(sale["currency"], d)
        level = sale.get("level", "retail")
        lines = []
        for line in sale["lines"]:
            item = items[line["sku"]]
            price = item["pack"][level] if line.get("pack") else item[f"{level}_{sale['currency'].lower()}"]
            lines.append([line, half_up(F(line["qty"]) * price) - line.get("discount", 0)])
        gross = sum(amount for _, amount in lines)
        total = gross - sale.get("cart_discount", 0)
        # Only a sale of costed goods has a cart discount, so it needs no sharing out here.
        assert not sale.get("cart_discount") or all(line["sku"] in cost for line, _ in lines)
        sales_usd += F(total) / r
        for line, amount in lines:
            units = F(line["qty"]) * factor(line["sku"], line.get("pack"))
            on_hand[line["sku"]] -= units
            if line["sku"] in cost:
                goods += units * cost[line["sku"]]
            else:
                uncosted += F(amount) / r
        for tender in sale["tenders"]:
            method, currency, amount = tender[:3]
            if method == "cash":
                drawer[currency] += amount
            elif method == "account":
                accounts[sale["customer"]] += amount
            elif method == "store_credit":
                wallets[sale["customer"]] -= amount
            else:
                fees += F(half_up(F(amount) * fee_percent[(method, currency)] / 100)) / rate(currency, d)
        for kind, currency, amount in sale["change"]:
            if kind == "cash":
                drawer[currency] -= amount
            else:
                wallets[sale["customer"]] += amount
        if key:
            kept[key] = (sale, r)
    for refund in day["refunds"]:
        counts["refunds"] += 1
        sale, r = kept[refund["sale"]]
        for sku, quantity, restock in refund["lines"]:
            sold = next(line for line in sale["lines"] if line["sku"] == sku)
            amount = half_up(F(quantity) * items[sku][f"retail_{sale['currency'].lower()}"])
            assert "discount" not in sold and F(sold["qty"]) == F(quantity)
            refunds_usd += F(amount) / r
            if sku not in cost:
                uncosted_back += F(amount) / r
            elif restock:
                goods -= F(quantity) * cost[sku]
            if restock:
                on_hand[sku] += F(quantity)
        for kind, currency, amount in refund["payouts"]:
            if kind == "cash":
                drawer[currency] -= amount
            else:
                wallets[sale["customer"]] += amount
    for event in day["cash"]:
        drawer[event["currency"]] -= event["amount"]
        if event["kind"] == "pay_out" and not event["approved"]:
            flags.append([d, "cash_not_allowed"])
    for paid in day["payments"]:
        drawer[paid["currency"]] += paid["amount"]
        accounts[paid["customer"]] -= half_up(F(paid["amount"]) / rate(paid["currency"], d))
    currencies = sorted({c for c, v in drawer.items()} | set(day["counted"]))
    shifts.append({"day": d, "expected": {c: drawer[c] for c in currencies},
                   "difference": {c: day["counted"].get(c, 0) - drawer[c] for c in currencies}})
    if d == DATA["damage"]["day"]:
        for sku, quantity in DATA["damage"]["lines"]:
            on_hand[sku] -= F(quantity)
            losses += F(quantity) * cost[sku]
    if d == DATA["count"]["day"]:
        count_lines = {}
        for sku, quantity in DATA["count"]["lines"]:
            difference = F(quantity) - on_hand[sku]
            count_lines[sku] = str(difference)
            on_hand[sku] += difference
            if sku in cost:
                losses -= difference * cost[sku]

office = shop_expenses = F(0)
for e in DATA["expenses"]:
    if e.get("reversed"):
        continue
    amount = F(e["amount"]) / rate(e["currency"], e["day"])
    if e["shop"]:
        shop_expenses += amount
    else:
        office += amount
for day in DATA["days"]:
    for event in day["cash"]:
        if event.get("reason") == "expense":
            shop_expenses += F(event["amount"]) / rate(event["currency"], day["day"])


def profit(expenses):
    out = {"sales": half_up(sales_usd), "refunds": half_up(refunds_usd), "left_out": half_up(uncosted) - half_up(uncosted_back),
           "cost_of_goods": half_up(goods), "fees": half_up(fees), "expenses": half_up(expenses), "stock_losses": half_up(losses)}
    out["profit"] = out["sales"] - sum(v for k, v in out.items() if k != "sales")
    out["covered_percent"] = math.floor(F(out["sales"] - half_up(uncosted)) * 100 / out["sales"])
    return out


plain = lambda q: str(int(q)) if q == int(q) else str(float(q))
result = {
    "profit": {"shop": profit(shop_expenses), "all": profit(shop_expenses + office), "whole_business_expenses": half_up(office)},
    "counts": dict(counts),
    "unit_costs": {sku: cost.get(sku) for sku in items},
    "stock": {sku: plain(on_hand[sku]) for sku in items},
    "count_differences": count_lines,
    "accounts": {c["key"]: accounts.get(c["key"], 0) for c in DATA["customers"]},
    "wallets": {c["key"]: wallets.get(c["key"], 0) for c in DATA["customers"]},
    "shifts": shifts,
    "shift_flags": flags,
}

if "--json" in sys.argv:
    Path(sys.argv[sys.argv.index("--json") + 1]).write_text(json.dumps(result, indent=1) + "\n", encoding="utf-8", newline="\n")
else:
    usd = lambda minor: f"{minor / 100:,.2f}"
    print("Profit, USD              shop         all shops")
    for k in result["profit"]["shop"]:
        a, b = result["profit"]["shop"][k], result["profit"]["all"][k]
        print(f"  {k:18}" + (f"{a:>10}%{b:>11}%" if k == "covered_percent" else f"{usd(a):>11}{usd(b):>12}"))
    print("Counts", result["counts"])
    print("Closing stock", {s: result["stock"][s] for s in NAMED})
    print("Low or out", {s: q for s, q in result["stock"].items() if float(q) <= items[s]["low_stock_at"]})
    print("Count differences", {s: q for s, q in count_lines.items() if q != "0"})
    for c in DATA["customers"]:
        print(f"  {c['name']:32} owes USD {usd(result['accounts'][c['key']]):>7}   store credit USD {usd(result['wallets'][c['key']]):>6}")
    for s in shifts:
        diff = {c: v / 100 for c, v in s["difference"].items() if v}
        print(f"  day {s['day']:>3}: expected", ", ".join(f"{c} {usd(v)}" for c, v in s["expected"].items()), "| difference", diff or "none",
              "| flag " + ", ".join(f for x, f in flags if x == s["day"]) if any(x == s["day"] for x, _ in flags) else "")
