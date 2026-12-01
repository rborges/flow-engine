const express = require('express');
const users = require('./routes/users');
const { ping } = require('./controllers/health');

const app = express();

app.use(express.json());
app.use('/api/users', users);
app.get('/ping', ping);
app.get('/inline', (req, res) => res.send('ok'));
// app.get('/commented', ping);

app.listen(3000);
