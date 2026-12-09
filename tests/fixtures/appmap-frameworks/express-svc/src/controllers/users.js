function list(req, res) {
  res.json([]);
}

function show(req, res) {
  res.json({});
}

function remove(req, res) {
  res.sendStatus(204);
}

module.exports = { list, show, remove };
