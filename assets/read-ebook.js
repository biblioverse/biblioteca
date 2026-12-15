import { createApp } from 'vue'
import ReadEBook from './ReadEbook.vue'

// EPUB reader (templates/book/reader-files-epub.html.twig): the options come from data attributes
document.addEventListener('DOMContentLoaded', () => {
    const element = document.getElementById('vue-book-reader')
    const data = element.dataset
    createApp(ReadEBook, {
        file: data.file,
        percent: data.percent,
        progressionUrl: data.progressionUrl,
        backUrl: data.backUrl,
        title: data.title,
        subtitle: data.subtitle,
        bookId: data.bookId,
        nextUrl: data.nextUrl,
        labels: JSON.parse(data.labels),
    }).mount(element)
})
