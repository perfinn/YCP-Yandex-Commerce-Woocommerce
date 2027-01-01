"""Run only on a disposable WooCommerce installation at 127.0.0.1:49186.
Use RUB, no tax, SKU sample (123.50, stock >= 5), SKU empty (stock 0),
no dimensions, and a temporary YCP key in YCP_TEST_TOKEN. Disable email.
This creates orders, records simulated payments and changes stock.
"""
import json
import os
import urllib.request
import uuid
from urllib.error import HTTPError

TOKEN = os.environ["YCP_TEST_TOKEN"]
BASE = "http://127.0.0.1:49186/ycp/api/v1/"


class LocalOnly(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        raise AssertionError("Unexpected redirect")


def call(route, body=None, expect=200, key=TOKEN, method=None):
    req = urllib.request.Request(
        BASE + route, data=json.dumps(body).encode() if body is not None else None,
        headers={"Authorization": "Bearer " + key, "Content-Type": "application/json"},
        method=method,
    )
    try:
        response = urllib.request.build_opener(LocalOnly).open(req, timeout=5)
    except HTTPError as error:
        response = error
    with response:
        data = json.load(response)
        assert response.code == expect, (route, response.code, data)
        print(response.code, route.split("?")[0])
        return data


sid = str(uuid.uuid4())
oid = str(uuid.uuid4())
call("warehouses", expect=401, key="wrong")
call("warehouses")
items = [dict(id="sample", quantity=2, decimal_final_price="123.50", final_price=124)]
basket = call("checkout/basket/check", {"items": items + [dict(id="empty", quantity=1)]})
assert basket["items"][1]["warehouses"][0]["available_quantity"] == 0
assert basket["items"][0]["dimensions"]["weight"] == 850
assert basket["items"][0]["decimal_final_price"] == "123.50"
call("checkout/basket/check", {"items": [dict(id="missing")]}, 404)
delivery = call("checkout/delivery/options", {"delivery_target": {"delivery_method": "pickup_point"}})
assert "start_interval" in delivery["delivery_options"][0]["delivery_date_interval"]
body = dict(session_id=sid, items=items, delivery=dict(price=100),
            customer=dict(full_name="Sample Buyer", email="test@example.invalid"))
call("checkout", {}, 400)
call("checkout", dict(body, items=items + [dict(id="missing", quantity=1)]), 409)
call("checkout", dict(body, items=[dict(id="sample", quantity=1, final_price=1)]), 409)
a = call("checkout", body, 201)
assert call("checkout", body, 201) == a
query = "?session_id=" + sid + "&order_id=" + oid
call("checkout/placed" + query, {}, 400)
call("checkout/placed" + query + "&payment_method=online", method="POST")
call("checkout/placed", dict(session_id=sid, order_id=oid, payment_method="online"))
call("checkout/cancel?session_id=" + sid, {}, 409)
s2 = str(uuid.uuid4())
assert call("checkout", dict(body, session_id=s2), 201) != a
call("checkout/cancel?session_id=" + s2, method="POST")
call("order/cancel?order_id=1", {}, 404)

# Optional variable product with three visible sizes, two available and one sold out.
parent = os.environ.get("YCP_TEST_MODEL_ID")
if parent:
    def basket_item(product_id):
        return call("checkout/basket/check", {"items": [{"id": product_id, "quantity": 1}]})["items"][0]

    main = basket_item(parent)
    variants = [main] + main["variations"]
    assert len(variants) == 3 and main["id"] != parent
    assert main["warehouses"][0]["available_quantity"] > 0
    assert any(v["warehouses"][0]["available_quantity"] == 0 for v in variants)
    for variant in variants:
        assert variant["characteristics"][0]["properties"]["value"]
        selected = basket_item(variant["id"])
        assert selected["id"] == variant["id"]
        assert {v["id"] for v in selected["variations"]} == {v["id"] for v in variants} - {variant["id"]}
    session = str(uuid.uuid4())
    line = dict(id=parent, quantity=1, decimal_final_price=main["decimal_final_price"])
    call("checkout", dict(session_id=session, items=[line]), 409)
    line["id"] = main["id"]
    call("checkout", dict(session_id=session, items=[line]), 201)
    call("checkout/cancel", dict(session_id=session))
