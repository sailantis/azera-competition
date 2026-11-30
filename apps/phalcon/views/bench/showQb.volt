{% if flash is not empty %}
<div class="flash">Item {{ flash|e }} (id {{ item.id|e }})</div>
{% endif %}

<h1>Item {{ item.id|e }}</h1>

<table>
    <tbody>
        <tr>
            <th>ID</th>
            <td>{{ item.id|e }}</td>
        </tr>
        <tr>
            <th>Title</th>
            <td>{{ item.title|e }}</td>
        </tr>
        <tr>
            <th>Created</th>
            <td>{{ item.created_at|e }}</td>
        </tr>
        <tr>
            <th>Status</th>
            <td>
                {% if item.id % 100 == 0 %}
                <span class="badge">Pinned</span>
                {% elseif item.id % 10 == 0 %}
                <span class="badge">Featured</span>
                {% else %}
                <span class="badge">Standard</span>
                {% endif %}
            </td>
        </tr>
    </tbody>
</table>

<p><a href="/items">← Back to items</a></p>

{% include 'partials/item_footer.volt' %}