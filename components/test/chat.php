<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Messaging Page</title>
<style>
body { font-family: Arial, sans-serif; display: flex; }
#conversations { width: 25%; border-right: 1px solid #ccc; padding: 10px; height: 100vh; overflow-y: auto; }
#chat { flex: 1; display: flex; flex-direction: column; }
#messages { flex: 1; padding: 10px; overflow-y: auto; }
.message { padding: 5px; margin: 5px 0; border-radius: 5px; }
.message.me { background: #dcf8c6; align-self: flex-end; }
.message.other { background: #f1f0f0; align-self: flex-start; }
#sendForm { display: flex; padding: 10px; border-top: 1px solid #ccc; }
#sendForm input { flex: 1; padding: 5px; }
#sendForm button { padding: 5px 10px; }
</style>
</head>
<body>

<div id="conversations"></div>

<div id="chat">
    <div id="messages"></div>
    <form id="sendForm">
        <input type="text" id="messageInput" placeholder="Type a message...">
        <button type="submit">Send</button>
    </form>
</div>

<script>
let currentConversation = null;

function fetchConversations() {
    fetch('conversations.php')
    .then(res => res.json())
    .then(data => {
        const convDiv = document.getElementById('conversations');
        convDiv.innerHTML = '';
        data.forEach(c => {
            const div = document.createElement('div');
            div.textContent = c.name;
            div.style.cursor = 'pointer';
            div.onclick = () => { currentConversation = c.id; fetchMessages(); };
            convDiv.appendChild(div);
        });
    });
}

function fetchMessages() {
    if(!currentConversation) return;
    fetch('messages.php?conversation_id=' + currentConversation)
    .then(res => res.json())
    .then(data => {
        const messagesDiv = document.getElementById('messages');
        messagesDiv.innerHTML = '';
        data.forEach(m => {
            const div = document.createElement('div');
            div.className = 'message ' + (m.sender_id == 1 ? 'me' : 'other'); // replace 1 with session user_id
            div.textContent = m.message + (m.is_edited ? ' (edited)' : '');
            messagesDiv.appendChild(div);
        });
        messagesDiv.scrollTop = messagesDiv.scrollHeight;
    });
}

document.getElementById('sendForm').addEventListener('submit', function(e){
    e.preventDefault();
    const msg = document.getElementById('messageInput').value;
    if(!msg || !currentConversation) return;
    fetch('send_message.php', {
        method: 'POST',
        headers: { 'Content-Type':'application/x-www-form-urlencoded' },
        body: 'conversation_id=' + currentConversation + '&message=' + encodeURIComponent(msg)
    }).then(() => {
        document.getElementById('messageInput').value = '';
        fetchMessages();
    });
});

fetchConversations();
setInterval(fetchMessages, 3000); // Polling every 3 seconds
</script>
</body>
</html>